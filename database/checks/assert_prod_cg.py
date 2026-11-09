#!/usr/bin/env python3
"""Guard: every production artifact's TTAXM_CG literal must be the COMPANY GROUP
(connect_jos_<company>), matching the filename, never the database name.

Regression this exists for: the persisted-tax PROD artifacts were first written with
`TTAXM_CG = 'jatpower_jos_<company>'`, which matches zero rows in T_TAX_MAP and would
have zeroed totalTax for every company on production. grep for the schema name did not
catch it; this does.
"""
import glob, os, re, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PATTERN = re.compile(r"TTAXM_CG` = '([^']+)'")
bad = 0
checked = 0
for path in sorted(glob.glob(os.path.join(ROOT, "views", "V_SALES_REPORT*.PROD.sql"))
                 + glob.glob(os.path.join(ROOT, "routines", "P_SALES_REPORT_TMP_PUSHDOWN*.PROD.sql"))):
    name = os.path.basename(path)
    m = re.search(r"jatpower_jos_(jatpt|jatcv|retail|service)", name)
    if not m:
        continue
    expect = "connect_jos_" + m.group(1)
    found = sorted(set(PATTERN.findall(open(path).read())))
    checked += 1
    if found != [expect]:
        bad += 1
        print("FAIL %s: TTAXM_CG literals %s, expected exactly ['%s']" % (name, found, expect))
    else:
        print("ok   %s: %s" % (name, expect))
print("\n%d files checked, %d failing" % (checked, bad))
sys.exit(1 if bad else 0)
