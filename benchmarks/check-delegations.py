"""Execute actual OrganizationGrantQuery SQL with minimal PHP builder stubs on SQLite."""

from delegation_probe import CLIP, END, START, active, check, cx, query

NOW = "2026-12-06 12:00:00"


r = query()
check(
    "four-column query preserves own workspace permission",
    ("dashboard.view", None, None, None) in r,
)
check(
    "delegation interval clipped by grantor control expiry",
    ("payment.approve", 2, START, CLIP) in r,
)
check("future grant inactive before start", ("payment.approve", 2) not in active(r))
check(
    "delegation activates at inclusive start",
    ("payment.approve", 2) in active(query(at=START), START),
)
check(
    "expires at exclusive control boundary",
    ("payment.approve", 2) not in active(query(at=CLIP), CLIP),
)
check(
    "exact scope never expands to descendant or sibling",
    not any(n == "payment.approve" and u != 2 for n, u, _, _ in r),
)
check(
    "base-only query excludes delegation",
    not any(n == "payment.approve" for n, _, _, _ in query(enabled=False)),
)
check(
    "grantor inherited role provides permission",
    ("payment.approve", 4) in active(query(uid=502)),
)
cx.execute(
    "INSERT INTO delegations VALUES (2,?,?,?,?,?,?,?,NULL)",
    ("bank", 501, 503, 1, 2, START, END),
)
check(
    "injected delegation chain cannot expand rights",
    not any(n == "payment.approve" for n, _, _, _ in query(uid=503, at=START)),
)
cx.execute(
    "INSERT INTO delegations VALUES (3,?,?,?,?,?,?,?,NULL)",
    ("bank", 504, 501, 1, 3, START, END),
)
check(
    "foreign grantor cannot delegate despite forged record",
    not any(n == "payment.approve" and u == 3 for n, u, _, _ in query()),
)
cx.execute(
    "INSERT INTO delegations VALUES (4,?,?,?,?,?,?,?,NULL)",
    ("bank", 502, 501, 2, 2, START, END),
)
check(
    "control permission cannot be delegated",
    not any(n == "kinship.delegate" and u is not None for n, u, _, _ in query()),
)
cx.execute("UPDATE users SET deleted_at=? WHERE id=502", (NOW,))
check(
    "deleted grantor cannot authorize",
    not any(n == "payment.approve" for n, _, _, _ in query()),
)
cx.execute("UPDATE users SET deleted_at=NULL WHERE id=502")
cx.execute("UPDATE delegations SET revoked_at=? WHERE id=1", (NOW,))
check(
    "revoked delegation no longer appears",
    not any(n == "payment.approve" for n, _, _, _ in query()),
)
cx.execute("UPDATE delegations SET revoked_at=NULL WHERE id=1")
cx.execute("DELETE FROM role_inheritance WHERE role_id=10")
check(
    "underlying inherited authority removed",
    not any(n == "payment.approve" for n, _, _, _ in query()),
)
cx.execute("INSERT INTO role_inheritance VALUES (10,11,'bank')")
cx.execute("DELETE FROM permission_role WHERE role_id=12")
check(
    "underlying delegation authority removed",
    not any(n == "payment.approve" for n, _, _, _ in query()),
)
# Restore the independent control grant and rename its canonical identity.
cx.execute("INSERT INTO permission_role VALUES (12,2)")
cx.execute("UPDATE permissions SET name='airvend.delegate' WHERE id=2")
check(
    "renamed control activates delegation",
    ("payment.approve", 2)
    in active(query(at=START, control="airvend.delegate"), START),
)
check(
    "old control name no longer confers authority",
    ("payment.approve", 2) not in active(query(at=START), START),
)
check(
    "renamed control itself cannot be delegated",
    not any(
        n == "airvend.delegate" and u is not None
        for n, u, _, _ in query(control="airvend.delegate")
    ),
)
cx.execute("INSERT INTO permissions VALUES (5,'kinship.roles.manage',NULL)")
cx.execute("INSERT INTO permission_user VALUES (502,5,'bank')")
cx.execute(
    "INSERT INTO delegations VALUES (5,?,?,?,?,?,?,?,NULL)",
    ("bank", 502, 501, 5, 2, START, END),
)
check(
    "administration control cannot be delegated",
    not any(
        n == "kinship.roles.manage" and u is not None
        for n, u, _, _ in query(control="airvend.delegate")
    ),
)
cx.execute("INSERT INTO permissions VALUES (6,'airvend.roles.create',NULL)")
cx.execute("INSERT INTO permission_user VALUES (502,6,'bank')")
cx.execute(
    "INSERT INTO delegations VALUES (6,?,?,?,?,?,?,?,NULL)",
    ("bank", 502, 501, 6, 2, START, END),
)
check(
    "management grant blocked in expanded SQL exclusion list",
    not any(
        n == "airvend.roles.create"
        for n, _, _, _ in query(at=START, control="airvend.delegate", management=True)
    ),
)
check(
    "management exclusion preserves ordinary delegated grants",
    ("payment.approve", 2)
    in active(query(at=START, control="airvend.delegate", management=True), START),
)
print("21 SQL assertions passed")
