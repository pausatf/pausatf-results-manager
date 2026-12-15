import unittest
import xml.etree.ElementTree as ET

from verify_reports import REQUIRED_SUITES, verify_bootstrap, verify_http, verify_unit


class ArchiveReportsTest(unittest.TestCase):
    def setUp(self):
        self.root = ET.Element('testsuite')
        for suite in REQUIRED_SUITES:
            ET.SubElement(self.root, 'testcase', {'class': 'Tests\\' + suite, 'assertions': '1'})

    def test_leaf_elements_fail_even_without_children(self):
        self.assertEqual(verify_unit(self.root), len(REQUIRED_SUITES))
        for tag in ('skipped', 'failure', 'error'):
            with self.subTest(tag=tag):
                element = ET.SubElement(self.root[0], tag)
                with self.assertRaisesRegex(ValueError, tag):
                    verify_unit(self.root)
                self.root[0].remove(element)

    def test_requires_assertions_and_all_suites(self):
        for case in self.root:
            case.set('assertions', '0')
        with self.assertRaisesRegex(ValueError, 'assertions'):
            verify_unit(self.root)
        self.root[0].set('assertions', '1')
        self.root.remove(self.root[-1])
        with self.assertRaisesRegex(ValueError, 'Missing'):
            verify_unit(self.root)

    def test_bootstrap_requires_installed_fixture_versions(self):
        report = dict(installed=True, wordpress_version='7.1.4', mysql_version='8.4.1')
        verify_bootstrap(report)
        for change in [dict(installed=False), dict(wordpress_version='7.0'), dict(mysql_version='8.0.1')]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                verify_bootstrap(report | change)

    def test_http_requires_complete_successful_run(self):
        checks = [{'passed': True} for _ in range(45)]
        report = dict(passed=True, executed=45, checks=checks)
        verify_http(report)
        for change in [dict(passed=False), dict(executed=46), dict(executed=44, checks=checks[:-1])]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                verify_http(report | change)
        checks[-1]['passed'] = False
        with self.assertRaises(ValueError):
            verify_http(report)
