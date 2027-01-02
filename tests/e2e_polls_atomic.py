"""A poll is saved whole or not at all (#148, docs/tasks/polls-hardening.md), on a real site.

Pins: tests/polls_atomic_lab.php: a new poll, other choices, a vote and a changed one, each move of a poll's life, who is told and a batch of notifications, with the connection
lost at every statement, the transaction taken back, and the answer of COMMIT lost; after each, no vote without its choice and nobody told twice. The same over HTTP,
and two people at the same moment: tests/e2e_polls_hardening.py.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_polls_atomic.py <state-dir>
Needs a site with tests/e2e_setup.php. Puts back what it changes; never run against a real site.
"""
import os, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from atomic_front import run_lab  # noqa: E402
from e2e_support import results  # noqa: E402

run_lab('polls_atomic_lab.php', 14, 250)
print('%d / %d' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
