"""Exercise the Laravel V7→V8 vacation planning journey on a disposable LOCAL fixture.

Run `seed` on a fresh browser-setup V7 installation at http://127.0.0.1:18087,
stop it, take the cold backup and upgrade its copy, then restart and run `verify`.
The fixture is populated via normal authenticated forms. Never use real data.
"""

import csv
import http.cookiejar
import io
import re
import secrets
import sys
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

BASE = 'http://127.0.0.1:18087'
PASSWORD = 'Disposable-Planning-Only-82!'
NAMES = ['planning-fixture-admin', 'planning-fixture-alice', 'planning-fixture-bob',
         'planning-fixture-carol', 'planning-fixture-outsider']
DEPARTMENT = 'Fixture Praxis'
OTHER_DEPARTMENT = 'Fixture Werkstatt'
PRIVATE_REASON = 'Fixture sensible Urlaubsbegründung'
TODAY = datetime.now(ZoneInfo('Europe/Berlin')).date()
VACATION_DATE = TODAY + timedelta(days=(7 - TODAY.weekday()) + 7)


class Browser:
    def __init__(self):
        self.csrf = None
        self.opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}),
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
        )

    def send(self, path, form=None):
        if form is not None:
            form = urllib.parse.urlencode(form).encode()
        req = urllib.request.Request(BASE + path, form)
        try:
            response = self.opener.open(req, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            body = response.read().decode()
            token = re.search(r'name="_token" value="([^"]+)"', body)
            if response.status == 200 and token:
                self.csrf = token[1]
            return response.status, body, response.geturl()

    def get(self, path, status=200):
        actual, body, _ = self.send(path)
        assert actual == status, (path, actual, status)
        return body

    def post(self, path, form, csrf_path=None, status=200):
        if '_token' not in form:
            form = {'_token': self.csrf or field(self.get(csrf_path or path), '_token'), **form}
        actual, body, url = self.send(path, form)
        assert actual == status, (path, actual, status)
        return body, url

    def login(self, name):
        _, url = self.post('/login.php', {'username': name, 'password': PASSWORD})
        assert 'login.php' not in url, ('login failed', name)
        return self


def field(body, name):
    found = re.search(r'name="' + re.escape(name) + r'" value="([^"]+)"', body)
    assert found, ('missing form field', name)
    return found[1]


def option(body, label):
    found = re.search(r'<option\s+value="(\d+)"[^>]*>\s*' + re.escape(label) + r'\s*</option>', body)
    assert found, ('missing option', label)
    return found[1]


def create_vacation(browser, date, reason, status=200):
    form = {'action': 'request', 'command_id': secrets.token_hex(16), 'start_date': date.isoformat(),
            'end_date': date.isoformat(), 'reason': reason}
    body, _ = browser.post('/vacation.php', form, status=status)
    if status == 200:
        article = re.search(r'<article[^>]*id="vacation-(\d+)"[^>]*>(.*?)</article>', body, re.S)
        assert article and reason in article[2], 'Vacation request is missing after confirmation'
        return article[1]
    return body


def leave_credits(browser):
    rows = csv.reader(io.StringIO(browser.get('/export_csv.php').lstrip('\ufeff')), delimiter=';')
    return [row for row in rows if len(row) == 9 and row[7] == 'Urlaub']


def seed():
    admin = Browser()
    page = admin.get('/register.php')
    assert 'name="setup_token"' not in page, 'Disposable browser-first setup required'
    _, url = admin.post('/setup.php', {'_token': field(page, '_token'), 'username': NAMES[0],
                        'email': 'planning-admin@example.invalid', 'password': PASSWORD,
                        'password_confirmation': PASSWORD})
    assert 'setup=complete' in url, 'An empty test installation is required'
    admin.login(NAMES[0])
    assert admin.send('/leave_account.php')[0] == 404
    assert admin.send('/coverage.php')[0] == 404
    for department in [DEPARTMENT, OTHER_DEPARTMENT]:
        admin.post('/admin.php', {'add_department': '1', 'department_name': department})
    page = admin.get('/admin.php')
    department = option(page, DEPARTMENT)
    other = option(page, OTHER_DEPARTMENT)
    for i, person in enumerate(NAMES[1:], 1):
        body, _ = admin.post('/admin.php', {'add_user': '1', 'username': person, 'password': PASSWORD,
                             'email': person+'@example.invalid', 'role': 'supervisor' if i == 2 else 'user',
                             'department': other if i == 4 else department, 'supervisor': '',
                             'regelarbeitszeit': '6' if i == 1 else '8', 'ueberstunden': '0'})
        assert person in body, ('fixture user creation failed', person)
    alice = Browser().login(NAMES[1])
    create_vacation(alice, VACATION_DATE, PRIVATE_REASON)
    print('PASS fresh V7, browser setup, admin/scoped users and pre-upgrade vacation request')


def verify():
    admin, alice, bob, carol, outsider = [Browser().login(name) for name in NAMES]
    verify_contract_preview(alice, bob)
    year = str(VACATION_DATE.year)
    page = admin.get('/leave_account.php?year='+year)
    alice_id, bob_id, outside_id = [option(page, name) for name in [NAMES[1], NAMES[2], NAMES[4]]]
    request_list = alice.get('/vacation.php')
    alice_request = re.search(r'<article[^>]*id="vacation-(\d+)"[^>]*>', request_list)[1]
    assert PRIVATE_REASON in request_list
    for user_id in [alice_id, bob_id, outside_id]:
        admin.post('/leave_account.php', {'action': 'allowance', 'user_id': user_id, 'year': year,
                   'kind': 'opening', 'days': '1', 'reason': 'Fixture Anfangsbestand', 'command_id': secrets.token_hex(16)})
    activation = '/leave_account.php?effective_on='+TODAY.isoformat()
    preview = admin.get(activation)
    admin.post(activation, {'action': 'activate', 'effective_on': TODAY.isoformat(),
                            'preview_hash': field(preview, 'preview_hash')})
    account = alice.get('/leave_account.php?year='+year)
    assert TODAY.isoformat() in account and 'Berücksichtigte Urlaubstage ab' in account
    alice.get('/leave_account.php?user='+outside_id, status=403)
    assert 'Nicht genug verfügbarer Urlaub' in create_vacation(alice, VACATION_DATE+timedelta(days=1),
                                                               'Fixture zweiter Urlaubstag', status=409)
    print('PASS existing request reserved once during account activation, no foreign balances and no overbooking')

    planning = admin.get('/coverage.php?date='+VACATION_DATE.isoformat())
    team = option(planning, DEPARTMENT)
    outside_team = option(planning, OTHER_DEPARTMENT)
    coverage_url = '/coverage.php?'+urllib.parse.urlencode({'team':team,'date':VACATION_DATE.isoformat()})
    page = admin.get(coverage_url)
    minimum = {'department_id': team, 'version': field(page, 'version'), 'reason': 'Fixture Teamminimum',
               **{f'minimum[{day}]': '3' if day == 1 else '' for day in range(1,8)}}
    admin.post(coverage_url, dict(minimum, _token='wrong'), status=403)
    carol.post(coverage_url, minimum, status=403)
    result, _ = admin.post(coverage_url, minimum)
    assert 'Die Mindestbesetzung wurde gespeichert.' in result
    carol.get('/coverage.php?team='+outside_team, status=403)
    page = carol.get(coverage_url)
    assert 'Offene Anträge (Personen)' in page and PRIVATE_REASON not in page
    assert NAMES[1] not in page and NAMES[2] not in page and 'name="minimum[1]"' not in page
    print('PASS private team totals, admin-only CSRF-bound minimum, pending people listed without disclosure')

    outside_request = create_vacation(outsider, VACATION_DATE, 'Fixture fremdes Team')
    bob_request = create_vacation(bob, VACATION_DATE+timedelta(days=2), 'Fixture eigener Antrag der Vertretung')
    review = '/vacation.php?scope=review&state=pending'
    alice_preview = review+'&preview='+alice_request
    if NAMES[1] in bob.get(review):
        raise AssertionError('Substitute already has authority before assignment')
    delegation = '/vacation_delegations.php'
    delegation_page, _ = admin.post(delegation, {'action': 'assign', 'department_id': team,
                    'reviewer_id': bob_id, 'start_date': TODAY.isoformat(),
                    'end_date': (TODAY+timedelta(days=14)).isoformat(), 'reason': 'Fixture Urlaubsvertretung'})
    delegation_id = field(delegation_page, 'delegation_id')
    team_requests = bob.get(review)
    assert NAMES[1] in team_requests and NAMES[4] not in team_requests
    assert all(NAMES[2] not in article for article in re.findall(r'<article[^>]*>.*?</article>', team_requests, re.S))
    bob.get(review+'&preview='+outside_request, status=403)
    bob.get(review+'&preview='+bob_request, status=403)
    assert leave_credits(alice) == [], 'Pending leave already credited'
    proposal = bob.get(alice_preview)
    assert 'Nach Freigabe unter Mindestbesetzung' in proposal
    cells = [re.findall(r'<t[hd]\b[^>]*>\s*([^<>]+?)\s*</t[hd]>', row)
             for row in re.findall(r'<tr\b[^>]*>(.*?)</tr>', proposal, re.S)]
    assert [VACATION_DATE.strftime('%d.%m.%Y'), '3', '2', '3'] in cells, 'Expected availability 3→2 at minimum 3'
    assert '06:00 h' in proposal, 'Six-hour part-time credit missing from preview'
    bob.post(review, {'action': 'approve', 'request_id': alice_request, 'revision': '1',
                      'command_id': secrets.token_hex(16), 'plan_hash': field(proposal, 'plan_hash'),
                      'reason': 'Fixture Freigabe trotz Mindestbesetzung'}, csrf_path=alice_preview)
    accepted = alice.get('/vacation.php')
    assert 'data-vacation-state="approved"' in accepted
    calendar_path = '/vacation.php?calendar=' + alice_request
    assert 'href="' + calendar_path[1:] + '"' in accepted
    with alice.opener.open(BASE + calendar_path) as response:
        assert response.headers.get_content_type() == 'text/calendar'
        assert response.headers.get_content_disposition() == 'attachment'
        assert 'no-store' in response.headers['Cache-Control']
        calendar = response.read().decode()
    assert 'DTSTART;VALUE=DATE:' + VACATION_DATE.strftime('%Y%m%d') in calendar
    assert 'DTEND;VALUE=DATE:' + (VACATION_DATE + timedelta(days=1)).strftime('%Y%m%d') in calendar
    assert PRIVATE_REASON not in calendar and not any(name in calendar for name in NAMES)
    bob.get(calendar_path, status=404)
    admin.get(calendar_path, status=404)
    alice.get(calendar_path + '&scope=review', status=400)
    credits = leave_credits(alice)
    assert len(credits) == 1 and credits[0][-1] == '360', 'Expected exact part-time credit in own export'
    print('PASS delegated 3→2 warning, reasoned approval, exact six-hour credit and no self/foreign review')

    alice.post('/vacation.php', {'action': 'request_cancel', 'request_id': alice_request, 'revision': '2',
                                'command_id': secrets.token_hex(16), 'reason': 'Fixture Stornowunsch'})
    alice.get(calendar_path, status=404)
    cancellation = '/vacation.php?scope=review&state=cancel_pending'
    assert NAMES[1] in bob.get(cancellation)
    admin.post(delegation, {'action': 'revoke', 'delegation_id': delegation_id, 'reason': 'Fixture Vertretung beendet'})
    assert NAMES[1] not in bob.get(cancellation)
    bob.post(cancellation, {'action': 'approve_cancel', 'request_id': alice_request, 'revision': '3',
                            'command_id': secrets.token_hex(16), 'reason': 'Fixture entzogene Vertretung'}, status=403)
    admin.post(cancellation, {'action': 'approve_cancel', 'request_id': alice_request, 'revision': '3',
                             'command_id': secrets.token_hex(16), 'reason': 'Fixture freigegebenes Storno'})
    assert 'data-vacation-state="cancelled"' in alice.get('/vacation.php')
    next_request = create_vacation(alice, VACATION_DATE+timedelta(days=1), 'Fixture freigegebener Resturlaub')
    print('PASS revocation effective for reads and decisions, approved cancellation restores allowance once')

    # Independent sessions deliberately race different command IDs for the same revision and displayed plan.
    second_admin = Browser().login(NAMES[0])
    review_next = review+'&preview='+next_request
    forms = []
    for session in [admin, second_admin]:
        page = session.get(review_next)
        forms.append({'_token': field(page, '_token'), 'action': 'approve', 'request_id': next_request,
                      'revision': '1', 'plan_hash': field(page, 'plan_hash'), 'command_id': secrets.token_hex(16),
                      'reason': 'Fixture parallele Freigabe'})
    with ThreadPoolExecutor(max_workers=2) as pool:
        requests = [pool.submit(session.send, review, form) for session, form in zip([admin, second_admin], forms)]
        results = sorted(future.result()[0] for future in requests)
    assert results == [200,409], ('Concurrent approvals must yield one commit', results)
    assert len(leave_credits(alice)) == 1, 'Concurrent decisions must produce exactly one surviving credit'
    assert 'Nicht genug verfügbarer Urlaub' in create_vacation(alice, VACATION_DATE+timedelta(days=3),
                                                               'Fixture erneute Überbuchung', status=409)
    print('PASS two independent approval requests produce one credit and one charged day')


def verify_contract_preview(alice, bob):
    path = '/contract_time_preview.php'
    assert Browser().send(path)[2].endswith('/login.php')
    dashboard = alice.get('/dashboard.php')
    assert 'Saldo aus Buchungen' in dashboard and 'href="contract_time_preview.php"' in dashboard
    with alice.opener.open(BASE + path, timeout=30) as response:
        assert 'no-store' in response.headers['Cache-Control']
        assert 'Vertragszeitkonto</h1>' in response.read().decode()
    form = {'month': '2026-01', 'employed_from': '2026-01-19', 'employed_through': '2026-01-19',
            'opening': '-02:15'}
    alice.post(path, {**form, '_token': 'invalid'}, status=403)
    alice.post(path, {**form, 'user_id': '2'}, status=400)
    alice.post(path, {**form, 'employed_through': '2026-01-18'}, status=400)
    alice_page, alice_url = alice.post(path, form)
    bob_page, _ = bob.post(path, form, csrf_path=path)
    assert alice_url == BASE + path and 'Solltag ohne Buchung' in alice_page
    assert '<time datetime="2026-01">01.2026</time>' in alice_page
    assert '<time datetime="2026-01-19">19.01.2026</time>' in alice_page
    assert '−08:15' in alice_page and '−10:15' in bob_page
    assert 'value="-02:15"' not in alice.get(path)
    print('PASS signed-in own preview with separate work models, invalid-input and CSRF rejection, no-store and no persisted inputs')


def verify_contract_account():
    admin, alice, bob = [Browser().login(name) for name in NAMES[:3]]
    path = '/contract_account.php'
    assert Browser().send(path)[2].endswith('/login.php')
    employee = option(admin.get(path), NAMES[1])
    target = path+'?user_id='+employee
    page = admin.get(target)
    original_reason = 'Synthetischer Anfangswert '+secrets.token_hex(4)
    updated_reason = 'Synthetische Korrektur '+secrets.token_hex(4)
    initial = {'user_id': employee, 'revision': field(page, 'revision'), 'command_id': field(page, 'command_id'),
               'employed_from': '2026-01-01', 'employed_through': '2026-01-19',
               'opening_on': '2026-01-19', 'opening': '-02:15', 'reason': original_reason}
    alice.get(path)
    alice.post(path, initial, status=403)
    bob.get(target, status=403)
    admin.post(path, {**initial, '_token': 'invalid'}, status=403)
    admin.post(path, {**initial, 'opening_on': '2026-01-20'}, status=400)
    admin.post(path, initial)
    admin.post(path, initial)
    admin.post(path, {**initial, 'command_id': secrets.token_hex(16)}, status=409)
    stored = alice.get(path)
    assert stored.count(original_reason) == 1 and 'name="command_id"' not in stored
    result, _ = alice.post('/contract_time_preview.php', {'use_opening': '1'})
    assert '−08:15' in result and 'datetime="2026-01-18"' not in result
    page = admin.get(target)
    admin.post(path, {**initial, 'revision': field(page, 'revision'), 'command_id': field(page, 'command_id'),
                      'opening': '01:15', 'reason': updated_reason})
    stored = alice.get(path)
    assert original_reason in stored and updated_reason in stored
    result, _ = alice.post('/contract_time_preview.php', {'use_opening': '1'})
    assert '−04:45' in result
    assert 'Besetzung' in admin.get('/coverage.php') and admin.get('/vacation.php')
    print('PASS V9 administration, employee isolation, idempotent and stale writes, revision history and opening-month preview')


def verify_contract_balance():
    admin, outsider, employee = [Browser().login(NAMES[i]) for i in [0, 2, 3]]
    path = '/contract_account.php'
    preview = '/contract_time_preview.php'
    person = option(admin.get(path), NAMES[3])
    target = path+'?user_id='+person
    page = admin.get(target)
    terms = {'user_id': person, 'revision': field(page, 'revision'), 'command_id': field(page, 'command_id'),
             'employed_from': '2026-01-01', 'employed_through': '2026-02-02', 'opening_on': '2026-01-30',
             'opening': '+02:00', 'reason': 'Synthetische Monatsübernahme'}
    admin.post(path, terms)
    outsider.get(target, status=403)
    employee.get(path)
    february = {'use_opening': '1', 'month': '2026-02'}
    result, _ = employee.post(preview, february)
    assert '−06:00' in result and '−14:00' in result
    page = admin.get(target).split('name="action" value="adjust_balance"', 1)[1]
    reason = 'Synthetische Saldoanpassung '+secrets.token_hex(4)
    adjustment = {'action': 'adjust_balance', 'user_id': person, 'revision': field(page, 'revision'),
                  'command_id': field(page, 'command_id'), 'effective_on': '2026-01-31', 'delta': '+01:15', 'reason': reason}
    employee.post(path, adjustment, status=403)
    admin.post(path, {**adjustment, '_token': 'invalid'}, status=403)
    admin.post(path, {**adjustment, 'effective_on': '2026-01-29'}, status=400)
    admin.post(path, adjustment)
    admin.post(path, adjustment)
    result, _ = employee.post(preview, february)
    assert '−04:45' in result and '−12:45' in result
    assert employee.get(path).count(reason) == 1
    assert reason not in outsider.get(path)
    admin.post(path, {**adjustment, 'command_id': secrets.token_hex(16), 'delta': '-01:15',
                      'reason': 'Synthetische Gegenbuchung'})
    result, _ = employee.post(preview, february)
    assert '−14:00' in result
    print('PASS V10 dated adjustment, exact replay, foreign-scope denial, automatic carry and counter-entry')


if __name__ == '__main__':
    assert sys.argv[1:] in [['seed'], ['verify'], ['preview'], ['contract'], ['balance']]
    if sys.argv[1] == 'balance':
        verify_contract_balance()
    elif sys.argv[1] == 'contract':
        verify_contract_account()
    elif sys.argv[1] == 'preview':
        verify_contract_preview(Browser().login(NAMES[1]), Browser().login(NAMES[2]))
    else:
        (seed if sys.argv[1] == 'seed' else verify)()
