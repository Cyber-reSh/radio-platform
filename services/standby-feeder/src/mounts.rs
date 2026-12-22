//! Mount-Abschnitte für die Konfiguration von Icecast und die Hörerzahlen aus dessen Verwaltungsliste.

use std::collections::HashMap;
use std::fmt;

/// An dieser Marke in der Vorlage trägt der Speiser die Mount-Abschnitte ein.
pub const MOUNT_MARKER: &str = "<!--STANDBY_MOUNTS-->";

#[derive(Debug, PartialEq, Eq)]
pub struct RenderError(pub String);

impl fmt::Display for RenderError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for RenderError {}

/// Name des Ausweich-Mounts zu einem Mount.
pub fn standby_mount(prefix: &str, mount: &str) -> String {
    format!("{prefix}{mount}")
}

/// Setzt hinter die Marke je Mount zwei Abschnitte: Der Mount bekommt den Ausweich samt Rückkehr der Hörer,
/// der Ausweich-Mount bleibt auf den Statusseiten unsichtbar. Ohne Mounts kommt die Vorlage unverändert zurück.
/// Der Ausweich-Mount trägt bewusst keine Hörergrenze: Mit `<max-listeners>0` weist Icecast 2.4.4 direkte Abrufe ab,
/// trennt aber auch die Hörer, die es selbst dorthin umzieht (gemessen am 22.12.2026).
pub fn render(base: &str, prefix: &str, mounts: &[&str]) -> Result<String, RenderError> {
    if base.matches(MOUNT_MARKER).count() != 1 {
        return Err(RenderError(format!(
            "Die Vorlage der Konfiguration enthält die Marke {MOUNT_MARKER} nicht genau einmal."
        )));
    }
    let mut sorted = mounts.to_vec();
    sorted.sort_unstable();
    sorted.dedup();
    let mut sections = String::from(MOUNT_MARKER);
    for mount in sorted {
        let name = escape(mount);
        let standby = escape(&standby_mount(prefix, mount));
        sections.push_str(&format!(
            "\n    <mount type=\"normal\">\n        <mount-name>{name}</mount-name>\n        <fallback-mount>{standby}</fallback-mount>\n        <fallback-override>1</fallback-override>\n    </mount>\n    <mount type=\"normal\">\n        <mount-name>{standby}</mount-name>\n        <hidden>1</hidden>\n        <public>0</public>\n    </mount>"
        ));
    }
    Ok(base.replacen(MOUNT_MARKER, &sections, 1))
}

fn escape(value: &str) -> String {
    value
        .replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
}

fn unescape(value: &str) -> String {
    value
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&amp;", "&")
}

/// Hörer je Mount aus `/admin/listmounts`. Die Liste nennt auch versteckte Mounts.
pub fn parse_listmounts(xml: &str) -> HashMap<String, u64> {
    let mut listeners = HashMap::new();
    let mut rest = xml;
    while let Some(start) = rest.find("<source mount=\"") {
        rest = &rest[start + "<source mount=\"".len()..];
        let Some(name_end) = rest.find('"') else {
            break;
        };
        let mount = unescape(&rest[..name_end]);
        let body = &rest[name_end..];
        let body = &body[..body.find("</source>").unwrap_or(body.len())];
        let count = body
            .split_once("<listeners>")
            .and_then(|(_, after)| after.split_once("</listeners>"))
            .and_then(|(number, _)| number.trim().parse().ok())
            .unwrap_or(0);
        listeners.insert(mount, count);
        rest = &rest[name_end..];
    }
    listeners
}

#[cfg(test)]
mod tests {
    use super::*;

    const BASE: &str = "<icecast>\n    <limits/>\n    <!--STANDBY_MOUNTS-->\n</icecast>\n";

    #[test]
    fn without_mounts_the_base_stays_as_it_is() {
        assert_eq!(render(BASE, "/_standby", &[]).unwrap(), BASE);
    }

    #[test]
    fn each_mount_gets_its_fallback_and_a_hidden_standby_mount() {
        let xml = render(BASE, "/_standby", &["/wismar/mp3", "/luebeck/aac"]).unwrap();
        assert_eq!(
            xml,
            "<icecast>\n    <limits/>\n    <!--STANDBY_MOUNTS-->\n    <mount type=\"normal\">\n        <mount-name>/luebeck/aac</mount-name>\n        <fallback-mount>/_standby/luebeck/aac</fallback-mount>\n        <fallback-override>1</fallback-override>\n    </mount>\n    <mount type=\"normal\">\n        <mount-name>/_standby/luebeck/aac</mount-name>\n        <hidden>1</hidden>\n        <public>0</public>\n    </mount>\n    <mount type=\"normal\">\n        <mount-name>/wismar/mp3</mount-name>\n        <fallback-mount>/_standby/wismar/mp3</fallback-mount>\n        <fallback-override>1</fallback-override>\n    </mount>\n    <mount type=\"normal\">\n        <mount-name>/_standby/wismar/mp3</mount-name>\n        <hidden>1</hidden>\n        <public>0</public>\n    </mount>\n</icecast>\n"
        );
    }

    #[test]
    fn order_and_repeats_of_the_input_do_not_change_the_result() {
        let a = render(BASE, "/_standby", &["/b/x", "/a/x"]).unwrap();
        let b = render(BASE, "/_standby", &["/a/x", "/b/x", "/a/x"]).unwrap();
        assert_eq!(a, b);
    }

    #[test]
    fn another_prefix_names_the_standby_mounts() {
        let xml = render(BASE, "/_pause", &["/a/x"]).unwrap();
        assert!(
            xml.contains("<fallback-mount>/_pause/a/x</fallback-mount>"),
            "{xml}"
        );
        assert!(
            xml.contains("<mount-name>/_pause/a/x</mount-name>"),
            "{xml}"
        );
        assert_eq!(standby_mount("/_pause", "/a/x"), "/_pause/a/x");
    }

    #[test]
    fn markup_in_names_is_escaped() {
        let xml = render(BASE, "/_standby", &["/a/<b>&\""]).unwrap();
        assert!(
            xml.contains("<mount-name>/a/&lt;b&gt;&amp;&quot;</mount-name>"),
            "{xml}"
        );
    }

    #[test]
    fn a_base_without_exactly_one_marker_is_rejected() {
        for base in [
            "<icecast></icecast>",
            "<!--STANDBY_MOUNTS--><!--STANDBY_MOUNTS-->",
        ] {
            assert_eq!(
                render(base, "/_standby", &["/a/x"]).unwrap_err().to_string(),
                "Die Vorlage der Konfiguration enthält die Marke <!--STANDBY_MOUNTS--> nicht genau einmal."
            );
        }
    }

    #[test]
    fn listeners_are_read_per_mount_including_hidden_ones() {
        // Antwort von Icecast 2.4.4, um einen zweiten Mount ergänzt.
        let xml = "<?xml version=\"1.0\"?>\n<icestats><source mount=\"/_standby/s/mp3\"><fallback></fallback><listeners>3</listeners><Connected>6</Connected><content-type>audio/mpeg</content-type></source><source mount=\"/s/mp3\"><fallback>/_standby/s/mp3</fallback><listeners>12</listeners><Connected>60</Connected><content-type>audio/mpeg</content-type></source><source mount=\"/a&amp;b\"><fallback></fallback></source></icestats>\n";
        let listeners = parse_listmounts(xml);
        assert_eq!(listeners.len(), 3);
        assert_eq!(listeners["/_standby/s/mp3"], 3);
        assert_eq!(listeners["/s/mp3"], 12);
        assert_eq!(listeners["/a&b"], 0);
    }

    #[test]
    fn a_list_without_sources_is_empty() {
        assert!(parse_listmounts("<?xml version=\"1.0\"?>\n<icestats/>").is_empty());
        assert!(parse_listmounts("").is_empty());
        assert!(parse_listmounts("<source mount=\"/offen").is_empty());
    }
}
