"""Source-level migration contract; actual Laravel migrations require PDO and Testbench."""

import re
from pathlib import Path

root = Path(__file__).resolve().parents[1]
db = root / "database"
expected = {
    "migrations": {
        "roles",
        "permissions",
        "permission_user",
        "permission_role",
        "role_user",
        "groups",
        "group_user",
        "group_role",
        "group_permission",
    },
    "organization-migrations": {
        "unit_types",
        "units",
        "positions",
        "memberships",
        "role_assignments",
        "role_inheritance",
        "delegations",
        "position_role",
        "permission_restrictions",
        "unit_leadership",
    },
    "audit-migrations": {"activities"},
    "outbox-migrations": {"activity_outbox"},
    "cache-migrations": {"authorization_revision"},
}
entities = {
    "roles",
    "permissions",
    "groups",
    "unit_types",
    "units",
    "positions",
    "memberships",
    "delegations",
    "activities",
    "permission_restrictions",
    "activity_outbox",
}
found = {}
for folder, names in expected.items():
    actual = set()
    for path in sorted((db / folder).glob("*.php")):
        match = re.fullmatch(
            r"\d{4}_\d{2}_\d{2}_\d{6}_create_(\w+)_table\.php", path.name
        )
        assert match, path
        name = match.group(1)
        assert name not in found, name
        actual.add(name)
        source = path.read_text()
        assert source.count("->create(") + source.count("Schema::create(") == 1, path
        assert source.count("dropIfExists(") == (
            2 if name == "authorization_revision" else 1
        ), path  # Revision migration also cleans up failed installs.
        assert (
            "Schema::table(" not in source
            and "->change(" not in source
            and "renameColumn(" not in source
        ), path
        assert ("$table->ulid('uuid')->unique();" in source) == (name in entities), path
        found[name] = (path.name, source)
        print("PASS:", name, "one create, one drop, expected ULID")
    assert actual == names, (folder, actual, names)
assert len(found) == 22
for child, parent in [
    ("units", "unit_types"),
    ("positions", "units"),
    ("memberships", "positions"),
    ("unit_leadership", "memberships"),
    ("unit_leadership", "positions"),
    ("role_assignments", "units"),
    ("role_inheritance", "roles"),
    ("delegations", "units"),
    ("group_role", "groups"),
    ("group_permission", "permissions"),
]:
    assert found[parent][0] < found[child][0], (parent, child)
activity = found["activities"][1]
assert "$table->string('workspace_id', 191)->nullable();" in activity
assert (
    "$table->string('reference', 67)->index('kinship_activity_reference_idx');"
    in activity
)
assert "['workspace_id', 'reference', 'id']" in activity
assert all(
    "'" + col + "'" not in activity
    for col in ["event_id", "subject_ref", "actor_reference", "audit_logs"]
)
assert "unique([$workspaceColumn, 'id'], 'ks_r_scope_uq')" in found["roles"][1]
print("PASS: activity final schema and role composite key")
