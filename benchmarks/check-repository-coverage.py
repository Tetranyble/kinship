"""Repository and public-identifier source coverage, not Laravel integration tests."""

import re
from pathlib import Path

root = Path(__file__).resolve().parents[1]
models = root / "src/Models"
repositories = root / "src/Repositories/Eloquents"
count = 0
for model in sorted(models.glob("*.php")):
    text = model.read_text()
    if re.search(r"\babstract\s+class\s+", text):
        continue
    repo = repositories / f"{model.stem}Repository.php"
    assert repo.exists(), model
    assert (
        "getRouteKeyName" in text
        or "use Uuidable;" in text
        or "extends StructureModel" in text
    ), model
    print(f"PASS: {model.stem} -> {repo.stem}; public route key defined/inherited")
    count += 1
assert count == 9
activity = (repositories / "ActivityRepository.php").read_text()
assert "extends ReadRepository" in activity and "extends BaseRepository" not in activity
assert "function append(" in activity
print("PASS: append-only Activity repository")
assert (repositories / "DelegationRepository.php").is_file()
print("PASS: service-managed delegation repository")
