"""Source-level coverage check; does not replace Laravel factory integration tests."""

import re
from pathlib import Path

root = Path(__file__).resolve().parents[1]
models = root / "src" / "Models"
factories = root / "database" / "factories"
count = 0
for model in sorted(models.rglob("*.php")):
    source = model.read_text()
    if re.search(r"\babstract\s+class\s+", source):
        continue
    name = model.stem
    factory = factories / model.relative_to(models).with_name(name + "Factory.php")
    assert factory.is_file(), f"Missing factory: {model}"
    assert "use HasFactory;" in source, f"Missing HasFactory: {model}"
    assert f"function newFactory(): {name}Factory" in source, (
        f"Missing explicit factory binding: {model}"
    )
    assert f"return {name}Factory::new();" in source, (
        f"Incorrect factory binding: {model}"
    )
    assert f"protected $model = {name}::class;" in factory.read_text(), (
        f"Incorrect model binding: {factory}"
    )
    print(f"PASS: {model.relative_to(models)} -> {factory.relative_to(factories)}")
    count += 1
assert count == 16, f"Unexpected concrete model count: {count}"
print(f"{count}/16 model-to-factory source mappings verified")
