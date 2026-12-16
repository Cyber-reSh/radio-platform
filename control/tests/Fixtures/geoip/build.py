# Baut die Testdatenbanken city.mmdb und asn.mmdb im Format von DB-IP Lite. Alle Daten sind erfunden und liegen in
# Dokumentationsnetzen (RFC 5737, RFC 3849). Aufruf:
#   docker run --rm -v "$PWD:/w" -w /w python:3.13-alpine sh -c "pip install -q mmdb-writer==0.2.5 && python build.py"
from mmdb_writer import MMDBWriter
from netaddr import IPSet

city = MMDBWriter(6, "DBIP-City-Lite", languages=["en"], description={"en": "Testdaten radio-platform"}, ipv4_compatible=True)
city.insert_network(IPSet(["203.0.113.0/25"]), {
    "country": {"iso_code": "DE", "names": {"en": "Germany"}},
    "subdivisions": [{"names": {"en": "Mecklenburg-Vorpommern"}}],
    "city": {"names": {"en": "Wismar"}},
})
city.insert_network(IPSet(["203.0.113.128/25"]), {
    "country": {"iso_code": "DE", "names": {"en": "Germany"}},
    "subdivisions": [{"names": {"en": "Schleswig-Holstein"}}],
    "city": {"names": {"en": "Lübeck"}},
})
city.insert_network(IPSet(["2001:db8::/48"]), {
    "country": {"iso_code": "AT", "names": {"en": "Austria"}},
    "subdivisions": [{"names": {"en": "Wien"}}],
    "city": {"names": {"en": "Wien"}},
})
city.to_db_file("city.mmdb")

asn = MMDBWriter(6, "DBIP-ASN-Lite", languages=["en"], description={"en": "Testdaten radio-platform"}, ipv4_compatible=True)
asn.insert_network(IPSet(["203.0.113.0/24"]), {"autonomous_system_number": 64500, "autonomous_system_organization": "Beispiel Heimnetz"})
asn.insert_network(IPSet(["198.51.100.0/24"]), {"autonomous_system_number": 64501, "autonomous_system_organization": "Beispiel Rechenzentrum"})
asn.insert_network(IPSet(["2001:db8::/32"]), {"autonomous_system_number": 64502, "autonomous_system_organization": "Beispiel Mobilfunk"})
asn.to_db_file("asn.mmdb")
print("ok")
