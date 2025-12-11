## Wake-on-LAN Web Button

### Overview

This is a very small PHP web app that sends a **Wake‑on‑LAN (WoL) magic packet** to a target machine on your local network when you click a button on its interface.

---


### Requirements

#### Standalone

- Web server
- PHP **8.2+** (tested with PHP 8.2)
- PHP **ext-sockets** enabled

#### Docker

- A `Dockerfile` and a Docker compose definition are included. Copy `docker-compose.example.yml` to `docker-compose.yml`.

---

### Configuration

The app reads its configuration from environment variables. You can provide them either via:
- a `.env` file in the project root, or
- the environment (e.g. Docker `environment:` section).

#### Supported variables

- **`TARGET_MAC`** (required):  
  MAC address of the machine to wake. Examples:
  - `00:11:22:33:44:55`
  - `00-11-22-33-44-55`

- **`BROADCAST_IP`** (optional):  
  Broadcast IP to send the WoL packet to, e.g. `192.168.1.255`.  
  If a broadcast IP is not set, the app will:
  - discover all non‑loopback IPv4 interfaces,  
  - compute each interface’s broadcast address, and  
  - send a WoL packet from each interface to its own broadcast address.

#### Create `.env` file

Copy `.env.example` to `.env` and adjust values as needed.

---

### Security considerations

- **No authentication**: anyone who can reach this page can trigger a WoL packet to the configured MAC address.
- **Recommended**:
  - Run this app only on **trusted local networks**.
  - Restrict access by firewall, reverse proxy, VPN, or HTTP auth in your web server.
  - Do **not** expose this app directly to the public internet.

---

### Troubleshooting

- **The target machine does not wake up**
  - Ensure WoL is enabled in the machine’s BIOS/UEFI and in the operating system.
  - Verify the MAC address is correct and the adapter is properly configured to support WoL functionality.
  - Try setting an explicit `BROADCAST_IP` that matches your LAN, e.g. `192.168.1.255`.
  - When `BROADCAST_IP` is not set, the app relies on `net_get_interfaces()` to enumerate interfaces; some environments may limit its visibility. Try specifying `BROADCAST_IP` explicitly and running the app on the same subnet as the target machine.


