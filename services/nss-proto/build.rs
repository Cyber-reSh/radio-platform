//! Übersetzt `node_stats.proto` mit protox; so braucht der Bau kein installiertes `protoc`.

fn main() -> Result<(), Box<dyn std::error::Error>> {
    println!("cargo:rerun-if-changed=node_stats.proto");
    let descriptors = protox::compile(["node_stats.proto"], ["."])?;
    tonic_prost_build::configure().compile_fds(descriptors)?;
    Ok(())
}
