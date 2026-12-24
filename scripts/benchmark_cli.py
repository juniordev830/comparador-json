"""Measure local aggregate comparison of synthetic documents, including startup."""
import json
import os
from pathlib import Path
import statistics
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP", "php")
print(subprocess.check_output([PHP, "-v"], text=True).splitlines()[0])
with tempfile.TemporaryDirectory() as folder:
    before, after = Path(folder) / "a.json", Path(folder) / "b.json"
    for count in (100, 1000, 10000):
        before.write_text(json.dumps({f"item{i}": i for i in range(count)}))
        after.write_text(json.dumps({f"item{i}": i + 1 for i in range(count)}))
        samples = []
        for sample in range(12):
            start = time.perf_counter()
            result = subprocess.run([PHP, str(ROOT / "cli/inspect.php"), str(before),
                str(after), "--summary-counts"], capture_output=True, timeout=30, check=True)
            elapsed = (time.perf_counter() - start) * 1000
            if json.loads(result.stdout) != {"total":count,"add":0,"remove":0,"replace":count}:
                raise RuntimeError("Contagem inesperada.")
            if sample >= 2:
                samples.append(elapsed)
        print(json.dumps({"records":count,"median_ms":round(statistics.median(samples),2),
            "max_ms":round(max(samples),2)}))
