//! PROXY-Protokoll Version 2: Der vorgelagerte Traefik stellt damit die Adresse des Absenders vor die Verbindung.
//! Gelesen wird es nur von vertrauten Absendern, sonst könnte jeder eine beliebige Adresse vortäuschen.

use std::net::{IpAddr, Ipv4Addr, Ipv6Addr, SocketAddr};

/// Die ersten zwölf Byte jeder Verbindung mit PROXY-Protokoll Version 2.
pub const SIGNATURE: &[u8] = b"\r\n\r\n\0\r\nQUIT\n";

/// Netz in der Schreibweise `10.0.0.0/8` oder einzelne Adresse.
#[derive(Clone, Copy, Debug)]
pub struct Cidr {
    address: IpAddr,
    bits: u8,
}

impl Cidr {
    /// Liste durch Komma getrennt; leer ergibt eine leere Liste.
    pub fn parse_list(value: &str) -> Result<Vec<Cidr>, String> {
        value
            .split(',')
            .map(str::trim)
            .filter(|entry| !entry.is_empty())
            .map(Cidr::parse)
            .collect()
    }

    fn parse(entry: &str) -> Result<Cidr, String> {
        let problem = || {
            format!("„{entry}“ ist kein Netz. Erwartet wird etwa 172.16.0.0/12 oder eine einzelne Adresse.")
        };
        let (address, bits) = match entry.split_once('/') {
            Some((address, bits)) => (address, Some(bits)),
            None => (entry, None),
        };
        let address: IpAddr = address.parse().map_err(|_| problem())?;
        let max = if address.is_ipv4() { 32 } else { 128 };
        let bits = match bits {
            Some(bits) => bits.parse::<u8>().map_err(|_| problem())?,
            None => max,
        };
        if bits > max {
            return Err(problem());
        }
        Ok(Cidr { address, bits })
    }

    pub fn contains(&self, ip: IpAddr) -> bool {
        let shift = |width: u32| width - u32::from(self.bits);
        match (self.address, ip.to_canonical()) {
            (IpAddr::V4(net), IpAddr::V4(ip)) => {
                self.bits == 0 || u32::from(net) >> shift(32) == u32::from(ip) >> shift(32)
            }
            (IpAddr::V6(net), IpAddr::V6(ip)) => {
                self.bits == 0 || u128::from(net) >> shift(128) == u128::from(ip) >> shift(128)
            }
            _ => false,
        }
    }
}

/// Ergebnis des Lesens: Länge des Kopfs, die Adresse des Absenders und der Port, auf dem die Verbindung beim Proxy
/// ankam, falls genannt.
#[derive(Debug, PartialEq)]
pub enum Parsed {
    /// Noch nicht genug Daten.
    Incomplete,
    /// Kein PROXY-Kopf am Anfang.
    Absent,
    Header {
        length: usize,
        source: Option<SocketAddr>,
        /// Zielport beim Proxy, etwa 443 für den Eingang mit TLS.
        entry_port: Option<u16>,
    },
    Invalid,
}

pub fn parse(buffer: &[u8]) -> Parsed {
    let prefix = buffer.len().min(SIGNATURE.len());
    if buffer[..prefix] != SIGNATURE[..prefix] {
        return Parsed::Absent;
    }
    if buffer.len() < 16 {
        return Parsed::Incomplete;
    }
    if buffer[12] >> 4 != 2 {
        return Parsed::Invalid;
    }
    let length = 16 + usize::from(u16::from_be_bytes([buffer[14], buffer[15]]));
    if buffer.len() < length {
        return Parsed::Incomplete;
    }
    let body = &buffer[16..length];
    // 0x20: Verbindung des Proxys selbst (etwa eine Prüfung), dann gilt keine fremde Adresse.
    let proxied = buffer[12] & 0x0F == 1;
    let source = match buffer[13] >> 4 {
        1 if proxied && body.len() >= 12 => Some(SocketAddr::new(
            IpAddr::V4(Ipv4Addr::new(body[0], body[1], body[2], body[3])),
            u16::from_be_bytes([body[8], body[9]]),
        )),
        2 if proxied && body.len() >= 36 => {
            let mut octets = [0u8; 16];
            octets.copy_from_slice(&body[..16]);
            Some(SocketAddr::new(
                IpAddr::V6(Ipv6Addr::from(octets)),
                u16::from_be_bytes([body[32], body[33]]),
            ))
        }
        _ => None,
    };
    let entry_port = match buffer[13] >> 4 {
        1 if proxied && body.len() >= 12 => Some(u16::from_be_bytes([body[10], body[11]])),
        2 if proxied && body.len() >= 36 => Some(u16::from_be_bytes([body[34], body[35]])),
        _ => None,
    };
    Parsed::Header {
        length,
        source,
        entry_port,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reads_ipv4_source() {
        let mut data = SIGNATURE.to_vec();
        data.extend_from_slice(&[
            0x21, 0x11, 0, 12, 203, 0, 113, 7, 10, 0, 0, 1, 0x13, 0x88, 0x1F, 0x90,
        ]);
        assert_eq!(
            parse(&data),
            Parsed::Header {
                length: 28,
                source: Some("203.0.113.7:5000".parse().unwrap()),
                entry_port: Some(8080),
            }
        );
        assert_eq!(parse(&data[..20]), Parsed::Incomplete);
        assert_eq!(parse(b"PUT /live HTTP/1.1"), Parsed::Absent);
    }

    #[test]
    fn matches_networks() {
        let nets = Cidr::parse_list("172.16.0.0/12, 10.0.0.1").unwrap();
        let inside = |ip: &str| nets.iter().any(|n| n.contains(ip.parse().unwrap()));
        assert!(inside("172.21.0.4"));
        assert!(inside("10.0.0.1"));
        assert!(inside("::ffff:172.21.0.4"));
        assert!(!inside("10.0.0.2"));
        assert!(!inside("203.0.113.7"));
        assert!(Cidr::parse_list("unsinn").is_err());
    }
}
