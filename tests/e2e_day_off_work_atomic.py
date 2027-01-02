"""Work on a day off is saved whole or not at all (3.31.237, docs/tasks/work-on-day-off.md §13), on a real site.

Pins: tests/day_off_work_atomic_lab.php: every way of saving a request, a decision, a day called off, the substitute day a worked day earns and a leave taken from
it, with a fault at every statement; the rules after each (a request and its approval say the same, no approval left hanging, no day lost or earned twice, no
request before the site knows that it looks for them). The same over HTTP, with the connection cut on the way: tests/e2e_day_off_work.py.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_day_off_work_atomic.py <state-dir>
Needs a site with tests/e2e_setup.php. Puts back what it changes; never run against a real site.
"""
import os, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from atomic_front import run_lab  # noqa: E402
from e2e_support import results  # noqa: E402

run_lab('day_off_work_atomic_lab.php', 39, 1680, ('the first request of a site',))
print('%d / %d' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
