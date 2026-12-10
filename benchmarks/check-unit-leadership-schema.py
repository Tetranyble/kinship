"""SQLite relational equivalent of the new migration (not Laravel migration execution)."""
import sqlite3
from pathlib import Path

root = Path(__file__).resolve().parents[1]
source = next((root / 'database/organization-migrations').glob('*create_unit_leadership_table.php')).read_text()
for constraint in ["['workspace_id', 'unit_id']", "['workspace_id', 'unit_id', 'head_position_id']", "['workspace_id', 'acting_membership_id']"]:
    assert constraint in source
assert "unsignedBigInteger('unit_id')->primary()" in source

db = sqlite3.connect(':memory:')
db.execute('PRAGMA foreign_keys = ON')
db.executescript('''
CREATE TABLE units(id INTEGER PRIMARY KEY, workspace_id TEXT NOT NULL, UNIQUE(workspace_id,id));
CREATE TABLE positions(id INTEGER PRIMARY KEY, workspace_id TEXT NOT NULL, unit_id INTEGER NOT NULL,
  UNIQUE(workspace_id,unit_id,id), FOREIGN KEY(workspace_id,unit_id) REFERENCES units(workspace_id,id));
CREATE TABLE memberships(id INTEGER PRIMARY KEY, workspace_id TEXT NOT NULL, unit_id INTEGER NOT NULL,
  UNIQUE(workspace_id,id), FOREIGN KEY(workspace_id,unit_id) REFERENCES units(workspace_id,id));
CREATE TABLE unit_leadership(unit_id INTEGER PRIMARY KEY,workspace_id TEXT NOT NULL,
  head_position_id INTEGER,acting_membership_id INTEGER,acting_starts_at TEXT,acting_ends_at TEXT,
  FOREIGN KEY(workspace_id,unit_id) REFERENCES units(workspace_id,id) ON DELETE CASCADE,
  FOREIGN KEY(workspace_id,unit_id,head_position_id) REFERENCES positions(workspace_id,unit_id,id) ON DELETE RESTRICT,
  FOREIGN KEY(workspace_id,acting_membership_id) REFERENCES memberships(workspace_id,id) ON DELETE RESTRICT);
INSERT INTO units VALUES(1,'a'),(2,'a'),(3,'b');
INSERT INTO positions VALUES(10,'a',1),(20,'a',2),(30,'b',3);
INSERT INTO memberships VALUES(100,'a',1),(300,'b',3);
INSERT INTO unit_leadership(unit_id,workspace_id,head_position_id,acting_membership_id) VALUES(1,'a',10,100);
''')
def rejects(sql):
    try:
        db.execute(sql)
    except sqlite3.IntegrityError:
        print('PASS:', sql)
    else:
        raise AssertionError(sql)

rejects("INSERT INTO unit_leadership(unit_id,workspace_id) VALUES(1,'a')")
rejects('UPDATE unit_leadership SET head_position_id=20')
rejects('UPDATE unit_leadership SET head_position_id=30')
rejects('UPDATE unit_leadership SET acting_membership_id=300')
rejects('DELETE FROM positions WHERE id=10')
rejects('DELETE FROM memberships WHERE id=100')
db.execute('UPDATE unit_leadership SET head_position_id=NULL, acting_membership_id=NULL')
db.execute('DELETE FROM positions WHERE id=10')
db.execute('DELETE FROM memberships WHERE id=100')
db.execute('DELETE FROM units WHERE id=1')
assert db.execute('SELECT COUNT(*) FROM unit_leadership').fetchone()[0] == 0
assert db.execute('PRAGMA foreign_keys').fetchone()[0] == 1
print('PASS: explicit clearance permits deletion and unit removal cascades empty mapping')
print('PASS: foreign key enforcement remains enabled')
