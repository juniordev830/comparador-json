"""Build a deterministic local CLI candidate (no downloads or publication)."""
import argparse
import hashlib
from pathlib import Path
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PREFIX = "comparador-json-0.1.0/"
FILES = {
    "README.md": "docs/USO_CANDIDATO.md",
    "main.php": "main.php",
    "cli/inspect.php": "cli/inspect.php",
    "src/JsonInspector.php": "src/JsonInspector.php",
}


def build(destination: Path) -> None:
    files = {}
    for name, relative in FILES.items():
        source = ROOT / relative
        if source.resolve(strict=True) != source or not source.is_file():
            raise ValueError("Origem inesperada.")
        files[name] = source.read_bytes()
    files["SHA256SUMS"] = "".join(
        f"{hashlib.sha256(data).hexdigest()}  {name}\n"
        for name, data in sorted(files.items())).encode()
    # Use a trusted private parent directory; never overwrite existing files.
    with destination.open("xb") as output:
        try:
            with zipfile.ZipFile(output, "w", compression=zipfile.ZIP_STORED) as archive:
                for name, data in sorted(files.items()):
                    entry = zipfile.ZipInfo(PREFIX + name, (1980, 1, 1, 0, 0, 0))
                    entry.create_system = 3
                    entry.external_attr = 0o100644 << 16
                    archive.writestr(entry, data)
        except BaseException:
            destination.unlink()
            raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("destination", type=Path)
    args = parser.parse_args()
    try:
        build(args.destination)
    except (OSError, ValueError):
        parser.exit(2, "Pacote recusado: confira origem e destino novo.\n")


if __name__ == "__main__":
    main()
