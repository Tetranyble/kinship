"""Execute actual OrganizationGrantQuery SQL with minimal PHP builder stubs on SQLite."""
import json
import pathlib
import sqlite3
import subprocess

HERE = pathlib.Path(__file__).parent
NOW = '2026-12-06 12:00:00'
END = '2026-12-20 12:00:00'
CLIP = '2026-12-10 12:00:00'
START = '2026-12-08 12:00:00'

cx = sqlite3.connect(':memory:')
cx.executescript('''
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
''')


def query(uid=501, at=NOW, enabled=True, control="kinship.delegate", management=False):
    data = json.loads(subprocess.check_output(['php', str(HERE/'delegation-query-probe.php'), str(uid), at, str(int(enabled)), control, str(int(management))]))
    cur = cx.execute('SELECT name, unit_id, starts_at, expires_at FROM '+data['sql'], data['bindings'])
    assert [x[0] for x in cur.description] == ['name', 'unit_id', 'starts_at', 'expires_at']
    return set(cur.fetchall())


def active(rows, at=NOW):
    return {(n,u) for n,u,s,e in rows if (s is None or s <= at) and (e is None or at < e)}


def check(label, condition):
    assert condition, label
    print('PASS:', label)


r = query()
check('four-column query preserves own workspace permission', ('dashboard.view',None,None,None) in r)
check('delegation interval clipped by grantor control expiry', ('payment.approve',2,START,CLIP) in r)
check('future grant inactive before start', ('payment.approve',2) not in active(r))
check('delegation activates at inclusive start', ('payment.approve',2) in active(query(at=START),START))
check('expires at exclusive control boundary', ('payment.approve',2) not in active(query(at=CLIP),CLIP))
check('exact scope never expands to descendant or sibling', not any(n=='payment.approve' and u!=2 for n,u,_,_ in r))
check('base-only query excludes delegation', not any(n=='payment.approve' for n,_,_,_ in query(enabled=False)))
check('grantor inherited role provides permission', ('payment.approve',4) in active(query(uid=502)))
cx.execute('INSERT INTO delegations VALUES (2,?,?,?,?,?,?,?,NULL)',('bank',501,503,1,2,START,END))
check('injected delegation chain cannot expand rights', not any(n=='payment.approve' for n,_,_,_ in query(uid=503,at=START)))
cx.execute('INSERT INTO delegations VALUES (3,?,?,?,?,?,?,?,NULL)',('bank',504,501,1,3,START,END))
check('foreign grantor cannot delegate despite forged record', not any(n=='payment.approve' and u==3 for n,u,_,_ in query()))
cx.execute('INSERT INTO delegations VALUES (4,?,?,?,?,?,?,?,NULL)',('bank',502,501,2,2,START,END))
check('control permission cannot be delegated', not any(n=='kinship.delegate' and u is not None for n,u,_,_ in query()))
cx.execute('UPDATE users SET deleted_at=? WHERE id=502',(NOW,))
check('deleted grantor cannot authorize', not any(n=='payment.approve' for n,_,_,_ in query()))
cx.execute('UPDATE users SET deleted_at=NULL WHERE id=502')
cx.execute("UPDATE delegations SET revoked_at=? WHERE id=1",(NOW,))
check('revoked delegation no longer appears', not any(n=='payment.approve' for n,_,_,_ in query()))
cx.execute('UPDATE delegations SET revoked_at=NULL WHERE id=1')
cx.execute('DELETE FROM role_inheritance WHERE role_id=10')
check('underlying inherited authority removed', not any(n=='payment.approve' for n,_,_,_ in query()))
cx.execute("INSERT INTO role_inheritance VALUES (10,11,'bank')")
cx.execute('DELETE FROM permission_role WHERE role_id=12')
check('underlying delegation authority removed', not any(n=='payment.approve' for n,_,_,_ in query()))
# Restore the independent control grant and rename its canonical identity.
cx.execute('INSERT INTO permission_role VALUES (12,2)')
cx.execute("UPDATE permissions SET name='airvend.delegate' WHERE id=2")
check('renamed control activates delegation', ('payment.approve',2) in active(query(at=START,control='airvend.delegate'),START))
check('old control name no longer confers authority', ('payment.approve',2) not in active(query(at=START),START))
check('renamed control itself cannot be delegated', not any(n=='airvend.delegate' and u is not None for n,u,_,_ in query(control='airvend.delegate')))
cx.execute("INSERT INTO permissions VALUES (5,'kinship.roles.manage',NULL)")
cx.execute("INSERT INTO permission_user VALUES (502,5,'bank')")
cx.execute('INSERT INTO delegations VALUES (5,?,?,?,?,?,?,?,NULL)',('bank',502,501,5,2,START,END))
check('administration control cannot be delegated', not any(n=='kinship.roles.manage' and u is not None for n,u,_,_ in query(control='airvend.delegate')))
cx.execute("INSERT INTO permissions VALUES (6,'airvend.roles.create',NULL)")
cx.execute("INSERT INTO permission_user VALUES (502,6,'bank')")
cx.execute('INSERT INTO delegations VALUES (6,?,?,?,?,?,?,?,NULL)',('bank',502,501,6,2,START,END))
check('management grant blocked in expanded SQL exclusion list', not any(n=='airvend.roles.create' for n,_,_,_ in query(at=START,control='airvend.delegate',management=True)))
check('management exclusion preserves ordinary delegated grants', ('payment.approve',2) in active(query(at=START,control='airvend.delegate',management=True),START))
print('21 SQL assertions passed')
