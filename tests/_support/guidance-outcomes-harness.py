"""Run outcome regressions using the existing owned, disposable MariaDB server guards."""
import importlib.util
import sys
from pathlib import Path

support = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location('queue_harness', support / 'queue-isolated-harness.py')
harness = importlib.util.module_from_spec(spec)
spec.loader.exec_module(harness)
harness.TESTS['guidance'] = harness.ROOT / 'tests/unit/GuidanceOutcomesTest.php'
original_job = harness.OwnedJob

class OutcomeJob(original_job):
    def run(self, args, *positional, **keywords):
        args = [support / 'guidance-outcomes-phpunit.xml'
                if str(arg) == str(support / 'guidance-isolated-phpunit.xml') else arg for arg in args]
        return super().run(args, *positional, **keywords)

harness.OwnedJob = OutcomeJob
if __name__ == '__main__':
    if not harness.feasibility('guidance'):
        sys.exit(2)
    if '--run' in sys.argv:
        harness.execute('guidance')
