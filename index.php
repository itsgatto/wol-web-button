<?php

// Load environment variables from .env file.
loadDotEnv(__DIR__ . '/.env');

// Get MAC address and broadcast IP from environment variables.
$macAddress  = envOrDefault('TARGET_MAC', null);
$broadcastIp = envOrDefault('BROADCAST_IP', null);

// Initialize success and error handles.
$success = false;
$error   = null;

// Validate that the MAC address is not empty.
if (!isset($macAddress) || empty($macAddress)) {
    $error = 'MAC address cannot be empty';
    $success = false;
}

// If the request method is POST, send the Wake-on-LAN packet.
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !isset($error)) {
    try {
        if (isset($broadcastIp) && !empty($broadcastIp)) {
            // Send the Wake-on-LAN packet to the broadcast IP.
            wakeOnLan($macAddress, $broadcastIp);
        } else {
            // Send the Wake-on-LAN packet to all interfaces.
            wakeOnLanAllInterfaces($macAddress);
        }
        $success = true;
    } catch (Exception $e) {
        $error   = $e->getMessage();
        $success = false;
    }
}

/**
 * Get an environment variable with an optional default.
 *
 * @param string          $key
 * @param string|null     $default
 * @return string|null
 */
function envOrDefault(string $key, ?string $default = null): ?string
{
    $value = getenv($key);

    if ($value === false || $value === '') {
        return $default;
    }

    return $value;
}

/**
 * Load environment variables from a .env file, if it exists.
 *
 * @param string $path
 * @return void
 */
function loadDotEnv(string $path): void
{
    if (!is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);

        // Skip comments and empty lines
        if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
            continue;
        }

        // Allow "export KEY=VALUE" syntax
        if (str_starts_with($line, 'export ')) {
            $line = substr($line, 7);
        }

        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }

        $name  = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));

        // Strip optional surrounding quotes
        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $value = substr($value, 1, -1);
        }

        if ($name === '') {
            continue;
        }

        putenv("$name=$value");
        $_ENV[$name]    = $value;
        $_SERVER[$name] = $value;
    }
}

/**
 * Send a Wake-on-LAN (magic packet) using PHP sockets.
 *
 * @param string $macAddress MAC address in formats like "00:11:22:33:44:55" or "00-11-22-33-44-55"
 * @param string|null $broadcastIp Broadcast IP address (e.g. 192.168.0.255). If null, 255.255.255.255 is used.
 * @param int $port UDP port (commonly 7 or 9)
 * @param string|null $sourceIp Local IP/interface to send from (useful on Windows with multiple NICs)
 *
 * @throws Exception on validation or socket errors
 */
function wakeOnLan(string $macAddress, ?string $broadcastIp = null, int $port = 9, ?string $sourceIp = null): void
{
    // Normalize MAC (remove separators)
    $hexMac = preg_replace('/[^0-9A-Fa-f]/', '', $macAddress ?? '');

    if (strlen($hexMac) !== 12) {
        throw new Exception('Invalid MAC address: ' . $macAddress);
    }

    // Default broadcast if not provided
    if ($broadcastIp === null) {
        $broadcastIp = '255.255.255.255';
    }

    // Build MAC in binary
    $macBinary = '';
    for ($i = 0; $i < 6; $i++) {
        $macBinary .= chr(hexdec(substr($hexMac, $i * 2, 2)));
    }

    // Magic packet: 6 x 0xFF followed by 16 repetitions of MAC
    $packet = str_repeat(chr(0xFF), 6) . str_repeat($macBinary, 16);

    // Create UDP socket
    $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if ($socket === false) {
        throw new Exception('Could not create socket: ' . socket_strerror(socket_last_error()));
    }

    try {
        // Enable broadcast
        if (!@socket_set_option($socket, SOL_SOCKET, SO_BROADCAST, 1)) {
            throw new Exception('Could not set socket option SO_BROADCAST: ' . socket_strerror(socket_last_error($socket)));
        }

        // On Windows with multiple interfaces, binding to a specific local IP often fixes flaky behavior
        if ($sourceIp !== null) {
            if (!@socket_bind($socket, $sourceIp, 0)) {
                throw new Exception('Could not bind socket: ' . socket_strerror(socket_last_error($socket)));
            }
        }

        // Send the magic packet
        $length = strlen($packet);
        $sent   = @socket_sendto($socket, $packet, $length, 0, $broadcastIp, $port);
        if ($sent === false || $sent !== $length) {
            throw new Exception('Failed to send magic packet: ' . socket_strerror(socket_last_error($socket)));
        }
    } finally {
        if (is_resource($socket)) {
            socket_close($socket);
        }
    }
}

/**
 * Calculate broadcast targets (broadcast + matching source IP) for all interfaces.
 *
 * @return array<int, array{broadcast: string, source: string}>
 */
function getInterfaceBroadcastTargets(): array
{
    $targets = [];

    if (!function_exists('net_get_interfaces')) {
        return $targets;
    }

    $interfaces = net_get_interfaces();

    foreach ($interfaces as $name => $interface) {
        if (!isset($interface['unicast']) || !is_array($interface['unicast'])) {
            continue;
        }

        foreach ($interface['unicast'] as $unicast) {
            $ip      = $unicast['address'] ?? null;
            $netmask = $unicast['netmask'] ?? null;

            // We only care about IPv4 addresses with a netmask
            if (!$ip || !$netmask || strpos($ip, ':') !== false) {
                continue;
            }

            // Skip loopback and link-local ranges
            if ($ip === '127.0.0.1' || str_starts_with($ip, '169.254.')) {
                continue;
            }

            $ipLong      = ip2long($ip);
            $netmaskLong = ip2long($netmask);

            if ($ipLong === false || $netmaskLong === false) {
                continue;
            }

            // Calculate broadcast: ip | ~netmask
            $broadcastLong = $ipLong | (~$netmaskLong & 0xFFFFFFFF);
            $broadcast     = long2ip($broadcastLong);

            if ($broadcast === false) {
                continue;
            }

            $targets[] = [
                'broadcast' => $broadcast,
                'source'    => $ip,
            ];
        }
    }

    // Deduplicate by "broadcast:source"
    $unique = [];
    foreach ($targets as $target) {
        $key          = $target['broadcast'] . ':' . $target['source'];
        $unique[$key] = $target;
    }

    return array_values($unique);
}

/**
 * Send a Wake-on-LAN magic packet via all interface broadcast addresses.
 *
 * @param string $macAddress
 * @param int    $port
 *
 * @throws Exception
 */
function wakeOnLanAllInterfaces(string $macAddress, int $port = 9): void
{
    $targets = getInterfaceBroadcastTargets();

    // If we couldn't determine interfaces, fall back to limited broadcast without binding
    if (empty($targets)) {
        wakeOnLan($macAddress, null, $port, null);
        return;
    }

    foreach ($targets as $target) {
        wakeOnLan($macAddress, $target['broadcast'], $port, $target['source']);
    }
}

?>

<html>
    <head>
        <title>Wake on LAN</title>
        <style>
            * {
                margin: 0;
                padding: 0;
                box-sizing: border-box;
            }
            
            html, body {
                width: 100%;
                height: 100%;
                overflow: hidden;
            }
            
            body {
                display: flex;
                align-items: center;
                justify-content: center;
            }
            
            form {
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 0.75rem;
            }
            
            button {
                padding: 4rem 7rem;
                font-size: 5rem;
                font-weight: bold;
                cursor: pointer;
                border: none;
                border-radius: 0.5rem;
                background-color: #ff0000;
                color: white;
                transition: background-color 0.2s ease;
            }
            
            button:hover {
                background-color: #cc0000;
            }
            
            .status-message {
                font-size: 1rem;
                color: #15803d;
            }
            
            .status-message.error {
                color: #cc0000;
            }
        </style>
    </head>
<body>
    <form method="post">
        <button type="submit">DESPIERTA</button>
        <?php if ($success): ?>
            <p class="status-message">WoL packet sent!</p>
        <?php elseif ($error): ?>
            <p class="status-message error">Error: <?php echo $error; ?></p>
        <?php endif; ?>
    </form>
</body>
</html>