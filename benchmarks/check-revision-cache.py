"""Run the actual PHP trigger generator's SQLite DDL on two independent DB connections."""

import json
import sqlite3
import subprocess
import tempfile
from pathlib import Path

root = Path(__file__).resolve().parents[1]
php = r"""require $argv[1]; $q = fn($s) => '"'.str_replace('"','""',$s).'"'; $n = \Tetranyble\Kinship\Cache\RevisionTriggerSql::names('grants','revision'); $r = []; foreach (['sqlite','mysql','pgsql'] as $d) { $r[$d] = \Tetranyble\Kinship\Cache\RevisionTriggerSql::create($d,$q('grants'),$q('revision'),$n,$q); } $r['drop'] = \Tetranyble\Kinship\Cache\RevisionTriggerSql::drop('sqlite',$q('grants'),$n,$q); echo json_encode($r);"""
sql = json.loads(
    subprocess.check_output(
        ["php", "-r", php, str(root / "src/Cache/RevisionTriggerSql.php")]
    )
)
checks = 0


def check(name, result):
    global checks
    assert result, name
    checks += 1
    print("PASS:", name)


with tempfile.TemporaryDirectory() as tmp:
    path = str(Path(tmp) / "test.sqlite")
    a = sqlite3.connect(path, isolation_level=None)
    b = sqlite3.connect(path, isolation_level=None)
    a.execute("PRAGMA journal_mode=WAL")
    a.execute(
        "CREATE TABLE revision(id INTEGER PRIMARY KEY, revision INTEGER NOT NULL)"
    )
    a.execute("INSERT INTO revision VALUES(1,0)")
    a.execute("CREATE TABLE grants(id INTEGER PRIMARY KEY, permission TEXT NOT NULL)")
    for stmt in sql["sqlite"]:
        a.execute(stmt)
    rev = lambda db: db.execute("SELECT revision FROM revision WHERE id=1").fetchone()[
        0
    ]
    a.execute("INSERT INTO grants VALUES (1,'payment.create')")
    check("raw insert rotates committed generation", rev(a) == rev(b) == 1)
    old_cache = {rev(b): True}
    a.execute("BEGIN IMMEDIATE")
    a.execute("DELETE FROM grants WHERE id=1")
    check("writer sees transactional generation", rev(a) == 2)
    check("other reader cannot see uncommitted generation", rev(b) == 1)
    a.execute("ROLLBACK")
    check(
        "rollback restores generation and grant",
        rev(a) == rev(b) == 1
        and a.execute("SELECT COUNT(*) FROM grants").fetchone()[0] == 1,
    )
    a.execute("BEGIN IMMEDIATE")
    a.execute("DELETE FROM grants WHERE id=1")
    a.execute("COMMIT")
    check(
        "commit changes generation without any Redis callback",
        rev(b) == 2 and rev(b) not in old_cache,
    )
    a.execute("INSERT INTO grants VALUES (1,'payment.view')")
    a.execute("UPDATE grants SET permission='payment.approve' WHERE id=1")
    check("raw update rotates generation", rev(b) == 4)
    a.execute("BEGIN IMMEDIATE")
    a.execute("SAVEPOINT nested")
    a.execute("DELETE FROM grants")
    a.execute("ROLLBACK TO nested")
    a.execute("RELEASE nested")
    a.execute("COMMIT")
    check("nested rollback leaves revision unchanged", rev(b) == 4)
    for stmt in sql["drop"]:
        a.execute(stmt)
    check(
        "migration uninstall drops generated SQLite triggers",
        a.execute("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger'").fetchone()[
            0
        ]
        == 0,
    )
    a.close()
    b.close()
check(
    "MySQL generator emits three row triggers",
    len(sql["mysql"]) == 3 and all("FOR EACH ROW UPDATE" in s for s in sql["mysql"]),
)
check(
    "PostgreSQL generator emits statement trigger including truncate",
    len(sql["pgsql"]) == 2 and "OR TRUNCATE" in sql["pgsql"][1],
)
print(f"{checks} assertions passed (MySQL/PostgreSQL generation only, not executed).")
