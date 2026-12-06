"""Run a 3-process InnoDB race against a fresh disposable MySQL schema for evaluation token redemption."""
import json
import os
import secrets
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP = Path('C:/Users/udtoh_lmtzs7k/php83/php.exe')
if not PHP.is_file():
    found = shutil.which('php')
    PHP = Path(found) if found else PHP

SETUP = ROOT / 'tests' / '_support' / 'eval-race-setup.php'
WORKER = ROOT / 'tests' / '_support' / 'eval-token-race-worker.php'


def run_setup(action: str, schema: str, env: dict[str, str]) -> subprocess.CompletedProcess:
    return subprocess.run(
        [str(PHP), str(SETUP)],
        input=json.dumps({'action': action, 'schema': schema}),
        cwd=ROOT,
        env=env,
        capture_output=True,
        text=True,
        timeout=120,
        shell=False,
        check=False,
    )


def main() -> int:
    if not PHP.is_file():
        print('php binary not found', file=sys.stderr)
        return 2

    schema = 'humus_fresh_' + secrets.token_hex(8)
    owns_schema = False
    procs: list[subprocess.Popen] = []

    env = os.environ.copy()
    env.update({
        'FRESH_DATABASE_SCHEMA': schema,
        'FRESH_DATABASE_PORT': '3306',
        'CI_ENVIRONMENT': 'testing',
        'COUNSELLING_KEY': secrets.token_hex(32),
        'COUNSELLING_KEY_VERSION': '1',
        'database.defaultGroup': 'tests',
        'database.tests.hostname': '127.0.0.1',
        'database.tests.port': '3306',
        'database.tests.database': schema,
        'database.tests.username': 'root',
        'database.tests.password': '',
        'database.tests.DBDriver': 'MySQLi',
        'database.tests.DBPrefix': '',
        'database.default.hostname': '127.0.0.1',
        'database.default.port': '3306',
        'database.default.database': schema,
        'database.default.username': 'root',
        'database.default.password': '',
        'database.default.DBDriver': 'MySQLi',
        'database.default.DBPrefix': '',
    })

    try:
        created = run_setup('create', schema, env)
        if created.returncode != 0:
            print(created.stderr, file=sys.stderr)
            return created.returncode
        owns_schema = True

        seeded = run_setup('seed', schema, env)
        if seeded.returncode != 0:
            print('Seed failed:', seeded.stdout, seeded.stderr, file=sys.stderr)
            return 1

        job_json = seeded.stdout.strip().splitlines()[-1]

        for _ in range(3):
            p = subprocess.Popen(
                [str(PHP), str(WORKER)],
                cwd=ROOT,
                env=env,
                stdin=subprocess.PIPE,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                text=True,
                shell=False,
            )
            procs.append(p)
            assert p.stdin is not None and p.stdout is not None
            p.stdin.write(job_json + '\n')
            p.stdin.flush()
            ready = p.stdout.readline()
            if ready != 'READY\n':
                err = p.stderr.read() if p.stderr else ''
                print(f'Worker did not reach READY: {ready!r} err={err!r}', file=sys.stderr)
                return 1

        for p in procs:
            assert p.stdin is not None
            p.stdin.write('GO\n')
            p.stdin.flush()
            p.stdin.close()

        results = []
        for p in procs:
            assert p.stdout is not None and p.stderr is not None
            out = p.stdout.readline().strip()
            err = p.stderr.read().strip()
            rc = p.wait(timeout=30)
            if err:
                print(f'Worker stderr (rc={rc}): {err}', file=sys.stderr)
            results.append(json.loads(out))

        count_res = run_setup('count', schema, env)
        eval_rows = int(count_res.stdout.strip())
        statuses = [r.get('status') for r in results]
        redeemed = statuses.count('redeemed')
        conflicts = statuses.count('conflict_409')

        print(f'Race results: {results}')
        print(f'guidance_service_evaluations rows inserted: {eval_rows}')

        if redeemed != 1 or conflicts != 2 or eval_rows != 1:
            print('RACE CHECK FAILED: single-use token allowed duplicate or unexpected failure', file=sys.stderr)
            return 1

        print('PASS: 3 concurrent workers -> 1 redeemed, 2 rejected (409), exactly 1 evaluation row written.')
        return 0
    finally:
        for p in procs:
            if p.poll() is None:
                p.kill()
        if owns_schema:
            run_setup('drop', schema, env)


if __name__ == '__main__':
    raise SystemExit(main())
