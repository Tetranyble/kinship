"""Shared SQLite fixture and helpers for delegation SQL probes."""

import json
import sqlite3
import subprocess
from pathlib import Path

HERE = Path(__file__).parent
NOW = "2026-12-06 12:00:00"
END = "2026-12-20 12:00:00"
CLIP = "2026-12-10 12:00:00"
START = "2026-12-08 12:00:00"

cx = sqlite3.connect(":memory:")
cx.executescript("""
CREATE TABLE users(id INTEGER PRIMARY KEY, workspace_id TEXT, deleted_at TEXT);
CREATE TABLE units(id INTEGER PRIMARY KEY, workspace_id TEXT, parent_id INTEGER);
CREATE TABLE roles(id INTEGER PRIMARY KEY, workspace_id TEXT, deleted_at TEXT);
CREATE TABLE permissions(id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT);
CREATE TABLE groups(id INTEGER PRIMARY KEY, workspace_id TEXT, deleted_at TEXT);
CREATE TABLE role_assignments(user_id INTEGER, role_id INTEGER, unit_id INTEGER, workspace_id TEXT, include_descendants INTEGER, starts_at TEXT, expires_at TEXT);
CREATE TABLE role_inheritance(role_id INTEGER, inherited_role_id INTEGER, workspace_id TEXT);
CREATE TABLE role_user(user_id INTEGER, role_id INTEGER);
CREATE TABLE group_user(user_id INTEGER, group_id INTEGER);
CREATE TABLE group_role(group_id INTEGER, role_id INTEGER);
CREATE TABLE group_permission(group_id INTEGER, permission_id INTEGER);
CREATE TABLE permission_user(user_id INTEGER, permission_id INTEGER, workspace_id TEXT);
CREATE TABLE permission_role(role_id INTEGER, permission_id INTEGER);
CREATE TABLE delegations(id INTEGER PRIMARY KEY, workspace_id TEXT, grantor_id INTEGER, grantee_id INTEGER, permission_id INTEGER, unit_id INTEGER, starts_at TEXT, expires_at TEXT, revoked_at TEXT);
INSERT INTO users VALUES (501,'bank',NULL),(502,'bank',NULL),(503,'bank',NULL),(504,'other',NULL),(505,'bank',NULL);
INSERT INTO units VALUES (1,'bank',NULL),(2,'bank',1),(3,'bank',1),(4,'bank',2),(5,'other',NULL);
INSERT INTO roles VALUES (10,'bank',NULL),(11,'bank',NULL),(12,'bank',NULL);
INSERT INTO permissions VALUES (1,'payment.approve',NULL),(2,'kinship.delegate',NULL),(3,'payment.view',NULL),(4,'dashboard.view',NULL);
INSERT INTO permission_role VALUES (11,1),(12,2);
INSERT INTO role_inheritance VALUES (10,11,'bank');
INSERT INTO role_assignments VALUES (502,10,2,'bank',1,NULL,'2026-12-15 12:00:00'),(502,12,2,'bank',1,NULL,'2026-12-10 12:00:00');
INSERT INTO permission_user VALUES (501,4,'bank'),(503,2,'bank'),(501,2,'bank'),(504,1,'bank'),(504,2,'bank');
INSERT INTO delegations VALUES (1,'bank',502,501,1,2,'2026-12-08 12:00:00','2026-12-20 12:00:00',NULL);
""")


def query(uid=501, at=NOW, enabled=True, control="kinship.delegate", management=False):
    data = json.loads(
        subprocess.check_output(
            [
                "php",
                str(HERE / "delegation-query-probe.php"),
                str(uid),
                at,
                str(int(enabled)),
                control,
                str(int(management)),
            ]
        )
    )
    cur = cx.execute(
        "SELECT name, unit_id, starts_at, expires_at FROM " + data["sql"],
        data["bindings"],
    )
    assert [row[0] for row in cur.description] == [
        "name",
        "unit_id",
        "starts_at",
        "expires_at",
    ]
    return set(cur.fetchall())


def active(rows, at=NOW):
    return {
        (name, unit_id)
        for name, unit_id, starts_at, expires_at in rows
        if (starts_at is None or starts_at <= at)
        and (expires_at is None or at < expires_at)
    }


def check(label, condition):
    assert condition, label
    print("PASS:", label)
