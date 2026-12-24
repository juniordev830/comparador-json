import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP", "php")


class PackageTests(unittest.TestCase):
    def test_clean_reproducible_candidate(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            a, b = root / "a.zip", root / "b.zip"
            def package(destination):
                return subprocess.run([sys.executable, str(ROOT / "scripts/package_cli.py"),
                    str(destination)], capture_output=True, timeout=30)
            for path in a, b:
                self.assertEqual(package(path).returncode, 0)
            original = a.read_bytes()
            self.assertEqual(original, b.read_bytes())
            self.assertEqual(package(a).returncode, 2)
            self.assertEqual(a.read_bytes(), original)
            link = root / "link.zip"
            link.symlink_to(root / "missing.zip")
            self.assertEqual(package(link).returncode, 2)
            self.assertFalse((root / "missing.zip").exists())
            prefix = "comparador-json-0.1.0/"
            with zipfile.ZipFile(a) as archive:
                self.assertEqual(set(archive.namelist()), {prefix + name for name in (
                    "README.md", "main.php", "cli/inspect.php", "src/JsonInspector.php", "SHA256SUMS")})
                self.assertIsNone(archive.testzip())
                archive.extractall(root / "clean")
            app = root / "clean" / prefix
            for line in (app / "SHA256SUMS").read_text().splitlines():
                digest, name = line.split("  ", 1)
                self.assertEqual(hashlib.sha256((app / name).read_bytes()).hexdigest(), digest)
            inputs = [root / "before.json", root / "after.json"]
            originals = [b'{"fictional-key":1}', b'{"fictional-key":2}']
            for path, content in zip(inputs, originals):
                path.write_bytes(content)
            def run(*args):
                return subprocess.run([PHP, *map(str, args)], cwd=app, capture_output=True, timeout=30)
            self.assertEqual(run("main.php", "--self-test").returncode, 0)
            result = run("cli/inspect.php", *inputs, "--summary-counts", "--fail-on-diff")
            self.assertEqual(result.returncode, 1)
            self.assertEqual(result.stderr, b"")
            self.assertEqual(json.loads(result.stdout), {"total":1,"add":0,"remove":0,"replace":1})
            self.assertEqual(run("cli/inspect.php", *inputs, "--check").stdout, b"")
            self.assertEqual(run("cli/inspect.php", inputs[0], inputs[0], "--check").returncode, 0)
            self.assertEqual([path.read_bytes() for path in inputs], originals)


if __name__ == "__main__":
    unittest.main()
