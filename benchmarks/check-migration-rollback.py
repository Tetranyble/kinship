"""Reproduce SQLite RESTRICT rollback and exercise the corrected SQL sequence.
Laravel migration lifecycle itself is covered by ConsolidatedMigrationTest.
"""

import sqlite3
from pathlib import Path

root = Path(__file__).resolve().parents[1]
for table, column in [("units", "parent_id"), ("memberships", "reports_to_id")]:
    migration = next(
        (root / "database/organization-migrations").glob(f"*create_{table}_table.php")
    ).read_text()
    assert f"whereNotNull('{column}')->update(['{column}' => null])" in migration
    assert "$connection->transaction($drop)" in migration
    db = sqlite3.connect(":memory:")
    db.executescript(f"""
        PRAGMA foreign_keys = ON;
        CREATE TABLE {table} (id INTEGER PRIMARY KEY, workspace_id TEXT NOT NULL,
            {column} INTEGER NULL, UNIQUE(workspace_id, id),
            FOREIGN KEY (workspace_id, {column}) REFERENCES {table}(workspace_id, id) ON DELETE RESTRICT);
        INSERT INTO {table} VALUES (1, 'a', NULL), (2, 'a', 1);
    """)
    try:
        db.execute(f"DROP TABLE {table}")
        raise AssertionError("Uncorrected DROP unexpectedly passed")
    except sqlite3.IntegrityError:
        print(f"PASS: reproduced {table} self-reference failure")
    db.executescript(f"""
        CREATE TABLE dependent (id INTEGER PRIMARY KEY, workspace_id TEXT NOT NULL,
            subject_id INTEGER NOT NULL, FOREIGN KEY(workspace_id, subject_id)
            REFERENCES {table}(workspace_id, id) ON DELETE RESTRICT);
        INSERT INTO dependent VALUES (1, 'a', 2);
    """)

    def rollback_table(db=db, table=table, column=column):
        with db:
            db.execute(f"UPDATE {table} SET {column}=NULL WHERE {column} IS NOT NULL")
            db.execute(f"DROP TABLE {table}")

    try:
        rollback_table()
        raise AssertionError("External FK should prevent drop")
    except sqlite3.IntegrityError:
        assert db.execute(f"SELECT {column} FROM {table} WHERE id=2").fetchone() == (1,)
        print(
            f"PASS: failed {table} rollback restores hierarchy and retains inbound FK"
        )
    db.execute("DROP TABLE dependent")
    rollback_table()
    assert not db.execute(
        "SELECT name FROM sqlite_master WHERE name=?", (table,)
    ).fetchone()
    assert db.execute("PRAGMA foreign_keys").fetchone() == (1,)
    print(f"PASS: populated {table} rolls back with foreign keys enabled")
    db.close()
