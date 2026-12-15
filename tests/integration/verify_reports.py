"""Validate reports produced by the archive context workflow."""

import json
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

REQUIRED_SUITES = {
    'ArchiveBundleTest', 'ArchiveReviewTest', 'ArchiveViewTest',
    'ArchiveDatabaseTest', 'ArchiveWorkflowTest',
    'ArchiveCompetitionContextTest', 'ArchiveDerivedOriginTest',
    'ArchivePrintedListsTest',
}


def verify_unit(root):
    for tag in ('skipped', 'failure', 'error'):
        if next(root.iter(tag), None) is not None:
            raise ValueError(f'JUnit report contains {tag}')
    cases = list(root.iter('testcase'))
    observed = {case.get('class', '').rsplit('\\', 1)[-1] for case in cases}
    missing = REQUIRED_SUITES - observed
    if missing:
        raise ValueError(f'Missing archive suites: {sorted(missing)}')
    if sum(int(case.get('assertions', '0')) for case in cases) <= 0:
        raise ValueError('No assertions executed')
    return len(cases)


def verify_bootstrap(report):
    if report['installed'] is not True:
        raise ValueError('WordPress installation failed')
    if report['wordpress_version'] != '7.1.4' or not report['mysql_version'].startswith('8.4.'):
        raise ValueError('Expected WordPress 7.1.4 and MySQL 8.4')


def verify_http(report):
    checks = report['checks']
    if not isinstance(checks, list) or len(checks) < 45 or len(checks) != report['executed']:
        raise ValueError('Missing or inconsistent native HTTP checks')
    if report['passed'] is not True or any(check['passed'] is not True for check in checks):
        raise ValueError('Native HTTP checks failed')


if __name__ == '__main__':
    path = Path(sys.argv[1])
    if path.name == 'unit-native.xml':
        count = verify_unit(ET.parse(path).getroot())
        print('Executed', count, 'tests including all required archive suites')
    elif path.name == 'wordpress-bootstrap.json':
        verify_bootstrap(json.loads(path.read_text()))
    elif path.name == 'wordpress-http.json':
        verify_http(json.loads(path.read_text()))
    else:
        raise SystemExit('Unknown archive report')
