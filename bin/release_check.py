import argparse
import hashlib
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
NATIVE_CHECKS = {
    'native-queue': {'Production default uses the native queue', 'Only confirmed active fixed-list members enter native queue',
                     'Five foreign lists share one member with the master', 'No foreign-only recipient enters the owned job',
                     'Different active content on the same list permits a native handoff', 'Identical master blocked',
                     'Multiple queues blocked', 'Ambiguous list blocked', 'Missing list blocked', 'Unassigned recipient blocked',
                     *(label + ' blocked' for label in ('Retitled copy', 'Reformatted copy', 'Matching subject', 'Missing content',
                       'Unrecognized content', 'Altered header and footer', 'Metadata without message', 'Unknown nested content',
                       'Another child of the master', 'Wrong task type', 'Paused task', 'Inconsistent count', 'Replay')),
                     'Owned handoff leaves active foreign job intact', 'Foreign last slot leaves owned queue unreserved',
                     'Real foreign task completed', 'Independent completed campaign does not lock the day',
                     'Completed duplicate still blocks', 'Duplicate fixture restored before worker',
                     'Owned worker leaves completed foreign job intact',
                     'Native 20-second stop reserves only attempted recipients', 'At the native rate stop only 65 attempts exist',
                     'Still throttled worker creates no next reservation', 'Worker resumes with 66 and 67 exactly once',
                     'Unowned native task keeps its regular batch size', 'Earlier transport approval is not reused',
                     'Ambiguous individual reservation is never resubmitted', 'Opt-out and lost confirmation suppress pending recipients',
                     'Unsent master preserved and completed copy closed', 'Next Monday 18:30 gets a new copy and receipt',
                     'Late competing send stops the owned task before reserving'},
    'native-race': {'Eight ticks produce one authorized native task', 'Concurrent task closed without sending'},
    'native-preview-single': {'One RCPT and one To on the native SMTP wire', 'Message-ID matches the accepted DATA transaction',
                              'Fixed subject and plain technical body only', 'Consumed approval cannot send twice',
                              'No plan template list or queue change',
                              *('Extra destination denied before SMTP: ' + method for method in ('addAddress','addCC','addBCC'))},
    'native-preview-mixed': {'Invalid grant stopped before transport'},
    'native-preview-expired': {'Invalid grant stopped before transport'},
    'native-preview-refused': {'Unaccepted DATA is not an acceptance receipt', 'Uncertain attempt blocks a second submission',
                               'Uncertain receipt remains reserved'},
}
REQUIRED_CHECKS = {*NATIVE_CHECKS, 'unit', 'db-reservation', 'direct', 'direct-race', 'integration', 'handoff-failure', 'admin-security', 'concurrent-ticks',
                   'concurrent-reservations', 'tick-evidence', 'inactive-mailpoet', 'archive-race', 'lifecycle', 'admin-lifecycle', 'diagnostics', 'version-drift'}
RESERVATION_CHECKS = {
    'No named lock denies reservation', 'Lock on another connection denies reservation',
    'Idle owner can persist a reservation', 'Disabled autocommit denies reservation',
    'Lock lost at insertion denies reservation', 'Owner can reserve after refused probes', 'Named lock released',
    *(mode + suffix for mode in ('READ ONLY', 'READ WRITE')
      for suffix in (' transaction denies reservation', ' transaction was not ended by the guard')),
    *('Indeterminate connection result denies reservation: ' + kind for kind in ('missing', 'null', 'malformed')),
    *('Indeterminate transaction probe denies reservation: ' + kind for kind in ('missing', 'unexpected', 'substituted', 'false idle')),
    'Lock lost at preview insertion denies reservation', 'No synthetic preview receipt remains',
    'Preview: Disabled autocommit denies reservation', 'Preview: READ ONLY transaction denies reservation',
    'Preview: READ WRITE transaction denies reservation', 'Preview: Indeterminate transaction probe denies reservation: false idle',
}
CACHE_CHECKS = {
    'Active 16 MiB query cache with MIXED binary logging', 'Repeated preview SELECT hits the cache',
    'Warm preview insert and receipt update succeed', 'Only the synthetic receipt was removed',
    'Repeated plan and run SELECTs hit the cache', 'Warm weekly reservation persists once',
}


def suite_hash():
    digest = hashlib.sha256()
    files = sorted((ROOT / 'tests').glob('*')) + [ROOT / 'bin/verify.py', ROOT / 'bin/release_check.py']
    for source in files:
        if source.is_file():
            digest.update(str(source.relative_to(ROOT)).encode() + b'\0' + source.read_bytes())
    return digest.hexdigest()


def check(package_hash, reports, matrix, expected_suite):
    if len(reports) != len(matrix) or {report.get('case') for report in reports} != set(matrix):
        raise ValueError('Exactly one report is required for every matrix case.')
    for report in reports:
        if report.get('passed') is not True or report.get('package_sha256') != package_hash:
            raise ValueError('A failed report or a different package cannot authorize release.')
        if report.get('suite_sha256') != expected_suite or report.get('environment') != matrix[report['case']]:
            raise ValueError('Test suite or dependency versions changed; rerun verification.')
        if set(report.get('checks', {})) != REQUIRED_CHECKS:
            raise ValueError('Required checks are missing.')
        if not RESERVATION_CHECKS.issubset(report['checks']['db-reservation'].get('checks', {})):
            raise ValueError('Database reservation evidence is incomplete.')
        if report['case'] == 'mariadb-cache' and not CACHE_CHECKS.issubset(report['checks']['db-reservation']['checks']):
            raise ValueError('Warm MariaDB cache evidence is incomplete.')
        for name, assertions in NATIVE_CHECKS.items():
            if not assertions.issubset(report['checks'][name].get('checks', {})):
                raise ValueError(f'{name} evidence is incomplete.')
        queue = report['checks']['native-queue']
        if (queue.get('capture_count'), queue.get('worker_rate'), queue.get('external_deliveries')) != (67, 65, 0):
            raise ValueError('The native worker capture or rate limit does not match the test.')
        for name, result in {**report['checks'], 'closeout': report.get('closeout')}.items():
            if name == 'concurrent-reservations':
                if result != {'winner': 1, 'duplicates': 7}:
                    raise ValueError('Concurrency check failed.')
            elif not result or not result.get('checks') or not all(value is True for value in result['checks'].values()):
                raise ValueError(f'{name} did not pass every check.')
    return {'release_checks': 'passed', 'package_sha256': package_hash, 'cases': list(matrix)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description='Reject incomplete or stale release evidence. No network or deployment.')
    parser.add_argument('package', type=Path)
    parser.add_argument('reports', type=Path, nargs='+')
    args = parser.parse_args()
    result = check(hashlib.sha256(args.package.read_bytes()).hexdigest(),
                   [json.loads(path.read_text()) for path in args.reports],
                   json.loads((ROOT / 'tests/matrix.json').read_text()), suite_hash())
    print(json.dumps(result, indent=2))
