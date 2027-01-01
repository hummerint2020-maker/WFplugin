"""The daily workers' money is saved whole or not at all (3.31.236, docs/tasks/daily-worker-payouts.md), on a real site.

Pins: tests/daily_workers_atomic_lab.php: every way of saving a day, a change, an advance, a payout, its cancelling and its photo, a worker, a move and the
settings, with a fault at every statement; the rules of money after each (no day paid twice or locked by nothing, no advance taken twice). The same over HTTP,
with the connection cut on the way: tests/e2e_daily_payouts.py.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_daily_workers_atomic.py <state-dir>
Needs a site with tests/e2e_setup.php. Puts back what it changes; never run against a real site.
"""
import os, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from atomic_front import run_lab  # noqa: E402
from e2e_support import results  # noqa: E402

run_lab('daily_workers_atomic_lab.php', 20, 700)
print('%d / %d' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
