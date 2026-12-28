from copy import deepcopy
from pathlib import Path
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'bin'))
from release_check import check, CACHE_CHECKS, NATIVE_CHECKS, REQUIRED_CHECKS, RESERVATION_CHECKS


class ReleaseGateTest(unittest.TestCase):
    def setUp(self):
        self.matrix = {'one': {'wordpress': '7.1.4', 'php': '8.3.36', 'mailpoet': '5.44.0'}}
        checks = {name: {'checks': {'verified': True}} for name in REQUIRED_CHECKS}
        checks['db-reservation'] = {'checks': dict.fromkeys(RESERVATION_CHECKS, True)}
        for label, assertions in NATIVE_CHECKS.items():
            checks[label] = {'checks': dict.fromkeys(assertions, True)}
        checks['native-queue'].update(capture_count=67, worker_rate=65, external_deliveries=0)
        checks['concurrent-reservations'] = {'winner': 1, 'duplicates': 7}
        self.report = {'case': 'one', 'passed': True, 'package_sha256': 'package', 'suite_sha256': 'suite',
                       'environment': self.matrix['one'], 'checks': checks, 'closeout': {'checks': {'paused': True}}}

    def test_complete_evidence(self):
        self.assertEqual(check('package', [self.report], self.matrix, 'suite')['release_checks'], 'passed')

    def test_missing_case(self):
        with self.assertRaises(ValueError):
            check('package', [], self.matrix, 'suite')

    def test_stale_or_failed_evidence(self):
        for field, value in [('passed', False), ('package_sha256', 'old'), ('suite_sha256', 'old'),
                             ('environment', {}), ('checks', {}), ('closeout', None)]:
            report = deepcopy(self.report)
            report[field] = value
            with self.subTest(field=field), self.assertRaises(ValueError):
                check('package', [report], self.matrix, 'suite')

    def test_false_closeout(self):
        self.report['closeout']['checks']['paused'] = False
        with self.assertRaises(ValueError):
            check('package', [self.report], self.matrix, 'suite')

    def test_duplicate_campaigns(self):
        self.report['checks']['concurrent-reservations']['winner'] = 2
        with self.assertRaises(ValueError):
            check('package', [self.report], self.matrix, 'suite')

    def test_partial_database_proof(self):
        del self.report['checks']['db-reservation']['checks']['READ ONLY transaction denies reservation']
        with self.assertRaises(ValueError):
            check('package', [self.report], self.matrix, 'suite')

    def test_cache_evidence_is_mandatory(self):
        case = 'mariadb-cache'
        self.report['case'] = case
        matrix = {case: self.matrix['one']}
        checks = self.report['checks']['db-reservation']['checks']
        checks.update(dict.fromkeys(CACHE_CHECKS, True))
        self.assertEqual(check('package', [self.report], matrix, 'suite')['release_checks'], 'passed')
        for name in CACHE_CHECKS:
            del checks[name]
            with self.subTest(name=name), self.assertRaises(ValueError):
                check('package', [self.report], matrix, 'suite')
            checks[name] = True

    def test_partial_native_proof(self):
        for label, assertions in NATIVE_CHECKS.items():
            for name in assertions:
                report = deepcopy(self.report)
                del report['checks'][label]['checks'][name]
                with self.subTest(label=label, name=name), self.assertRaises(ValueError):
                    check('package', [report], self.matrix, 'suite')

    def test_incomplete_worker_restart(self):
        self.report['checks']['native-queue']['capture_count'] = 65
        with self.assertRaises(ValueError):
            check('package', [self.report], self.matrix, 'suite')


if __name__ == '__main__':
    unittest.main()
