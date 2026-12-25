//! Füllt die cloud-init-Vorlage eines Edge-Servers. Platzhalter haben die Form `{{NAME}}`.

use std::collections::BTreeMap;

/// Hetzner nimmt höchstens 32 KiB an Startdaten an.
pub const MAX_USER_DATA_BYTES: usize = 32 * 1024;

pub fn render(template: &str, values: &BTreeMap<String, String>) -> Result<String, String> {
    const HINT: &str = "Prüfe die Datei aus EAS_CLOUD_INIT_TEMPLATE.";
    let mut filled = String::with_capacity(template.len());
    let mut rest = template;
    while let Some(start) = rest.find("{{") {
        filled.push_str(&rest[..start]);
        let after = &rest[start + 2..];
        let Some(end) = after.find("}}") else {
            return Err(format!(
                "Die cloud-init-Vorlage hat einen Platzhalter ohne Ende („{{{{“ ohne „}}}}“). {HINT}"
            ));
        };
        let name = after[..end].trim();
        match values.get(name) {
            Some(value) => filled.push_str(value),
            None => {
                let known = values.keys().cloned().collect::<Vec<_>>().join(", ");
                return Err(format!(
                    "Die cloud-init-Vorlage nutzt den Platzhalter {{{{{name}}}}}, den eas nicht füllt. Bekannt sind: {known}. {HINT}"
                ));
            }
        }
        rest = &after[end + 2..];
    }
    filled.push_str(rest);
    if filled.len() > MAX_USER_DATA_BYTES {
        return Err(format!(
            "Die Startdaten des Edge sind mit {} Bytes zu groß; Hetzner nimmt höchstens 32 KiB. Kürze die Vorlage. {HINT}",
            filled.len()
        ));
    }
    Ok(filled)
}
