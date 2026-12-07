"""Execute the production recursive SQL through the PHP probe using SQLite."""

import json
import subprocess
from pathlib import Path

from delegation_probe import CLIP, NOW, START, active, check, cx

HERE = Path(__file__).parent
cx.executescript("""
CREATE TABLE positions(id INTEGER PRIMARY KEY, workspace_id TEXT, unit_id INTEGER);
CREATE TABLE memberships(user_id INTEGER, workspace_id TEXT, unit_id INTEGER, position_id INTEGER, status TEXT, starts_at TEXT, ends_at TEXT);
CREATE TABLE position_role(workspace_id TEXT, position_id INTEGER, role_id INTEGER, include_descendants INTEGER);
CREATE TABLE permission_restrictions(workspace_id TEXT, user_id INTEGER, permission_id INTEGER, unit_id INTEGER, starts_at TEXT, expires_at TEXT);
INSERT INTO positions VALUES(1,'bank',2),(2,'bank',3),(3,'other',5);
INSERT INTO memberships VALUES(501,'bank',2,1,'active','2026-12-06 00:00:00',NULL),(505,'bank',2,1,'active','2026-12-06 00:00:00',NULL),(503,'bank',3,2,'active','2026-12-09 00:00:00','2026-12-12 00:00:00');
INSERT INTO position_role VALUES('bank',1,10,1),('bank',2,10,0),('bank',1,12,1);
""")


def appointment_query(uid=501, at=NOW, delegated=False):
    data = json.loads(
        subprocess.check_output(
            [
                "php",
                str(HERE / "delegation-query-probe.php"),
                str(uid),
                at,
                str(int(delegated)),
                "kinship.delegate",
                "0",
                "1",
            ]
        )
    )
    cur = cx.execute(
        "SELECT name, unit_id, starts_at, expires_at FROM " + data["sql"],
        data["bindings"],
    )
    assert [x[0] for x in cur.description] == [
        "name",
        "unit_id",
        "starts_at",
        "expires_at",
    ]
    return set(cur.fetchall())


check(
    "same position grants same role to two people",
    all(("payment.approve", 2) in active(appointment_query(uid)) for uid in (501, 505)),
)
check(
    "position grants inherit role and expand descendants",
    ("payment.approve", 4) in active(appointment_query()),
)
check(
    "no workspace or sibling authority from position",
    not any(
        n == "payment.approve" and u in (None, 1, 3, 5)
        for n, u, *_ in appointment_query()
    ),
)
check(
    "reserved control filtered at position source",
    not any(
        n == "kinship.delegate" and u is not None for n, u, *_ in appointment_query()
    ),
)
check(
    "future appointment returned for cache boundary",
    ("payment.approve", 3, "2026-12-09 00:00:00", "2026-12-12 00:00:00")
    in appointment_query(503),
)
check(
    "future appointment not active prematurely",
    ("payment.approve", 3) not in active(appointment_query(503)),
)
check(
    "appointment expiry removes authority",
    ("payment.approve", 3)
    not in active(appointment_query(503, "2026-12-12 00:00:00"), "2026-12-12 00:00:00"),
)
cx.execute("UPDATE memberships SET status='suspended' WHERE user_id=505")
check(
    "suspension revokes only affected member",
    ("payment.approve", 2) not in active(appointment_query(505))
    and ("payment.approve", 2) in active(appointment_query(501)),
)
cx.execute("UPDATE memberships SET status='active' WHERE user_id=505")
cx.execute(
    "INSERT INTO memberships VALUES(505,'bank',3,1,'active','2026-12-06 00:00:00',NULL)"
)
check(
    "forged mismatched position unit does not grant sibling",
    ("payment.approve", 3) not in active(appointment_query(505)),
)
cx.execute("INSERT INTO position_role VALUES('other',1,10,1)")
check(
    "wrong workspace mapping ignored",
    ("payment.approve", 5) not in active(appointment_query(505)),
)
# Recipient 501 already has an independent position grant, so remove it to isolate delegation.
cx.execute("DELETE FROM memberships WHERE user_id=501")
check(
    "issuer unrestricted delegation preserved",
    ("payment.approve", 2, START, CLIP) in appointment_query(delegated=True),
)
cx.execute(
    "INSERT INTO permission_restrictions VALUES('bank',502,1,2,'2026-12-09 00:00:00','2026-12-09 12:00:00')"
)
r = appointment_query(delegated=True)
check(
    "issuer restriction splits delegation before restriction",
    ("payment.approve", 2, START, "2026-12-09 00:00:00") in r,
)
check(
    "issuer restriction splits delegation after restriction",
    ("payment.approve", 2, "2026-12-09 12:00:00", CLIP) in r,
)
check(
    "delegation denied during issuer restriction",
    ("payment.approve", 2) not in active(r, "2026-12-09 06:00:00"),
)
check(
    "delegation resumes at restriction exclusive expiry",
    ("payment.approve", 2) in active(r, "2026-12-09 12:00:00"),
)
cx.execute(
    "INSERT INTO permission_restrictions VALUES('bank',502,2,NULL,'2026-12-09 10:00:00',NULL)"
)
check(
    "workspace control restriction suppresses remaining delegation",
    ("payment.approve", 2)
    not in active(appointment_query(delegated=True), "2026-12-09 12:00:00"),
)
cx.execute("DELETE FROM permission_restrictions")
cx.execute(
    "INSERT INTO permission_restrictions VALUES('other',502,1,2,'2026-12-08 00:00:00',NULL)"
)
check(
    "foreign restriction cannot affect delegation",
    ("payment.approve", 2, START, CLIP) in appointment_query(delegated=True),
)
print("17 position/delegation SQL assertions passed")
