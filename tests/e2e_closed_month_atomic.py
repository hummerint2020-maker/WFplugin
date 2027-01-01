"""A change of a closed payroll month is saved with its difference in pay, or not at all (3.31.235, docs/tasks/leave-closed-month.md §9 and §15).

Runs tests/closed_month_lab.php: a leave, a cancellation, overtime, an early leave and a day changed or reset by hand, from each page that decides them, with the
connection closed, lost, the transaction taken back by the server and the answer of COMMIT lost, at every statement. What the screens say: tests/e2e_leave_closed_month.py.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_closed_month_atomic.py <state-dir>
Needs a MySQL or MariaDB site it may wipe Workforce One's data on; never run against a real site.
"""
import os, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from atomic_front import run_lab  # noqa: E402
from e2e_support import HERE, results, wp  # noqa: E402

wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
run_lab('closed_month_lab.php', 15, 1500)
print(f'{sum(results)} / {len(results)}')
sys.exit(0 if all(results) else 1)
