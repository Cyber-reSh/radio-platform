# Abbilder für die Prüfungen, gebaut mit docker buildx bake: Alle Ziele einer Gruppe entstehen gleichzeitig, gemeinsame
# Stufen (Rust, Liquidsoap) nur einmal. Das Encoder-Abbild enthält FDK-AAC und bleibt auf dem Rechner, der es baut.
#   TAG=lauf-1 docker buildx bake -f tests/ci/images.hcl --load e2e

# Kennung des Laufs. Mehrere Läufe teilen sich auf eigenen Runnern ein Docker; jeder braucht deshalb eigene Namen.
variable "TAG" { default = "test" }
# „gha“ legt die Schichten im Zwischenspeicher von GitHub ab. Eigene Runner behalten sie im eigenen Docker.
variable "CACHE" { default = "" }

function "cache_from" {
  params = [scopes]
  result = CACHE == "gha" ? [for scope in scopes : "type=gha,scope=${scope}"] : []
}
function "cache_to" {
  params = [scope]
  result = CACHE == "gha" ? ["type=gha,scope=${scope},mode=max"] : []
}

group "encoder-check" { targets = ["liquidsoap", "icecast", "tools"] }
group "e2e" { targets = ["control", "encoder", "icecast", "balancer", "tools", "nss"] }

target "liquidsoap" {
  dockerfile = "encoder/Dockerfile"
  target     = "liquidsoap-runtime"
  tags       = ["radio-platform-liquidsoap:${TAG}"]
  cache-from = cache_from(["encoder-liquidsoap"])
  cache-to   = cache_to("encoder-liquidsoap")
}
target "encoder" {
  dockerfile = "encoder/Dockerfile"
  tags       = ["radio-platform-encoder:${TAG}"]
  cache-from = cache_from(["encoder-liquidsoap", "encoder-runtime"])
  cache-to   = cache_to("encoder-runtime")
}
target "tools" {
  dockerfile = "encoder/tests/tools.Dockerfile"
  tags       = ["radio-platform-encoder-tools:${TAG}"]
  cache-from = cache_from(["encoder-tools"])
  cache-to   = cache_to("encoder-tools")
}
target "icecast" {
  dockerfile = "icecast/Dockerfile"
  tags       = ["radio-platform-icecast:${TAG}"]
  cache-from = cache_from(["icecast"])
  cache-to   = cache_to("icecast")
}
target "balancer" {
  dockerfile = "balancer/Dockerfile"
  tags       = ["radio-platform-balancer:${TAG}"]
  cache-from = cache_from(["balancer"])
  cache-to   = cache_to("balancer")
}
target "control" {
  dockerfile = "control/docker/Dockerfile"
  tags       = ["radio-platform-control:${TAG}"]
  cache-from = cache_from(["control"])
  cache-to   = cache_to("control")
}
target "backup" {
  dockerfile = "backup/Dockerfile"
  tags       = ["radio-platform-backup:${TAG}"]
  cache-from = cache_from(["backup"])
  cache-to   = cache_to("backup")
}
target "nss" {
  dockerfile = "nss/Dockerfile"
  tags       = ["radio-platform-nss:${TAG}"]
  cache-from = cache_from(["nss"])
  cache-to   = cache_to("nss")
}
target "eas" {
  dockerfile = "eas/Dockerfile"
  tags       = ["radio-platform-eas:${TAG}"]
  cache-from = cache_from(["eas"])
  cache-to   = cache_to("eas")
}
# Lastgenerator für deploy/edge/tests/scale.sh; bleibt auf dem Rechner, der den Lasttest fährt.
target "loadgen" {
  dockerfile = "loadgen/Dockerfile"
  tags       = ["radio-platform-loadgen:${TAG}"]
  cache-from = cache_from(["loadgen"])
  cache-to   = cache_to("loadgen")
}
