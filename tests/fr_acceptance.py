"""Functional acceptance checks (FR-01 to FR-36) for tests/local_smoke.py.

Each check drives the real pages over HTTP as a signed-in role, using the forms
the pages render, and confirms the saved result in the disposable database.
It uses its own users (ids 100+) and trips, so the other smoke checks keep
their fixtures. Called from local_smoke.py; not meant to run on its own.
"""
import json
import re
import time
from html.parser import HTMLParser


class PageForms(HTMLParser):
    """Every form on a page: action, fields with their default values, and buttons."""

    def __init__(self, body):
        super().__init__()
        self.forms, self._form, self._select, self._textarea = [], None, None, None
        self.feed(body.decode('utf-8', 'replace') if isinstance(body, bytes) else body)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self._form = {'action': a.get('action') or '', 'fields': {}, 'buttons': [], 'radios': {}}
            return
        if self._form is None:
            return
        name = a.get('name')
        if tag == 'input' and name:
            kind = (a.get('type') or 'text').lower()
            if kind in ('checkbox', 'radio'):
                if kind == 'radio':
                    self._form['radios'].setdefault(name, []).append(a.get('value', ''))
                if 'checked' in a:
                    self._form['fields'][name] = a.get('value', 'on')
            elif kind in ('submit', 'button', 'image'):
                self._form['buttons'].append((name, a.get('value', '')))
            elif kind != 'file':
                self._form['fields'][name] = a.get('value', '')
        elif tag == 'select' and name:
            self._select = [name, None, None]
        elif tag == 'option' and self._select is not None:
            value = a.get('value')
            if self._select[1] is None:
                self._select[1] = value
            if 'selected' in a:
                self._select[2] = value
        elif tag == 'textarea' and name:
            self._textarea = name
            self._form['fields'][name] = ''
        elif tag == 'button' and name:
            self._form['buttons'].append((name, a.get('value', '')))

    def handle_data(self, data):
        if self._textarea and self._form is not None:
            self._form['fields'][self._textarea] += data
        if self._select is not None and self._select[1] is None:
            pass

    def handle_endtag(self, tag):
        if tag == 'select' and self._select is not None and self._form is not None:
            name, first, chosen = self._select
            self._form['fields'][name] = chosen if chosen is not None else (first or '')
            self._select = None
        elif tag == 'textarea':
            self._textarea = None
        elif tag == 'form' and self._form is not None:
            self.forms.append(self._form)
            self._form = None


def find_form(body, action, has=None, button=None):
    """The first form posting to a URL containing `action` whose fields include `has`
    (dict of name to value, value None meaning present) and that offers `button`."""
    for form in PageForms(body).forms:
        if action not in form['action']:
            continue
        if has and any(form['fields'].get(k) != v if v is not None else k not in form['fields'] for k, v in has.items()):
            continue
        if button and button not in form['buttons'] and button[0] not in form['fields']:
            continue
        return form
    return None


def run(ctx):
    base, Client, sql, check, password = ctx['base'], ctx['Client'], ctx['sql'], ctx['check'], ctx['password']
    pw_hash = ctx['pw_hash']

    def submit(client, page, action, data=None, has=None, button=None):
        status, _, body = client.request(page)
        assert status == 200, (page, status)
        form = find_form(body, action, has, button)
        assert form is not None, f'no form {action} {has} {button} on {page}'
        fields = dict(form['fields'])
        if button:
            fields[button[0]] = button[1]
        fields.update(data or {})
        return client.request(form['action'] if form['action'].startswith('/') else action, fields)

    def page_text(client, path):
        return client.request(path)[2].decode('utf-8', 'replace')

    # Users for these checks only: owner, editor, commenter, viewer, a stranger.
    people = {'a-owner': 101, 'a-editor': 102, 'a-commenter': 103, 'a-viewer': 104, 'a-stranger': 105}
    for name, uid in people.items():
        sql(f"INSERT INTO users(id,name,email,password_hash,email_verified_at,role) VALUES "
            f"({uid},'{name}','{name}@example.test','{pw_hash}',UTC_TIMESTAMP(),'customer')")

    def login(name):
        client = Client(base)
        token = client.token('/auth/login.php')
        status, _, _ = client.request('/auth/login.php', {'csrf_token': token, 'email': f'{name}@example.test', 'password': password})
        assert status == 302, ('login', name, status)
        return client

    owner = login('a-owner')

    # FR-05 trip creation: details, then review, then create.
    status, _, body = submit(owner, '/customer/trips/create.php', '/customer/trips/create.php', {
        'name': 'Acceptance Trip', 'destination': 'Cebu City', 'start_date': '2027-05-01', 'end_date': '2027-05-04',
        'budget_currency': 'PHP', 'budget_amount': '20000', 'time_zone': 'Asia/Manila', 'pace': 'balanced',
        'notes': 'Acceptance notes', 'status': 'planning'}, button=('action', 'skip'))
    assert status == 200, status
    form = find_form(body, '/customer/trips/create.php', button=('action', 'create'))
    assert form is not None, 'no review form'
    fields = dict(form['fields']); fields['action'] = 'create'
    status, headers, _ = owner.request('/customer/trips/create.php', fields)
    trip = sql("SELECT id FROM trips WHERE name='Acceptance Trip' AND user_id=101")
    check('FR-05 owner creates a trip with name, destination, dates, budget, currency, time zone and notes',
          status == 302 and trip != '' and sql(f"SELECT CONCAT_WS('|',destination,start_date,end_date,budget_currency,budget_amount,time_zone,notes,status) FROM trips WHERE id={trip}")
          == 'Cebu City|2027-05-01|2027-05-04|PHP|20000.00|Asia/Manila|Acceptance notes|planning'
          and sql(f"SELECT role FROM trip_memberships WHERE trip_id={trip} AND user_id=101") == 'owner')
    T = int(trip)
    ctx['trip'] = T
    view = f'/customer/trips/view.php?id={T}'

    # FR-01 authentication: password sign-in (all logins above), generic refusal,
    # and Google tokens that fail verification are refused before any account change.
    check('FR-01 verified user signs in with email and password and reaches the dashboard',
          owner.request('/customer/dashboard.php')[0] == 200)
    for label, email in [('wrong password', 'a-owner@example.test'), ('unknown email', 'nobody-here@example.test')]:
        guest = Client(base)
        status, _, body = guest.request('/auth/login.php', {'csrf_token': guest.token('/auth/login.php'),
                                                            'email': email, 'password': 'Wrong-Password-1'})
        check(f'FR-01 {label} gets the same generic refusal and no session',
              status == 200 and b'Incorrect email or password.' in body and guest.request('/customer/dashboard.php')[0] == 302)

    def b64(obj):
        import base64
        return base64.urlsafe_b64encode(json.dumps(obj).encode()).rstrip(b'=').decode()
    claims = {'iss': 'accounts.google.com', 'aud': ctx['google_client_id'], 'sub': 'forged-subject', 'email': 'forged@example.test',
              'email_verified': True, 'exp': int(time.time()) + 600}
    for alg in ['none', 'HS256']:
        forged = b64({'alg': alg, 'typ': 'JWT', 'kid': 'x'}) + '.' + b64(claims) + '.' + ('' if alg == 'none' else 'c2lnbmF0dXJl')
        guest = Client(base)
        status, _, _ = guest.request('/auth/google_login.php', {'csrf_token': guest.token('/auth/login.php'), 'credential': forged})
        check(f'FR-01 Google sign-in refuses a forged {alg} token and creates no account',
              status == 401 and sql("SELECT COUNT(*) FROM users WHERE email='forged@example.test'") == '0'
              and guest.request('/customer/dashboard.php')[0] == 302)

    # FR-02 email verification: new accounts start unverified, cannot sign in,
    # and a single-use, expiring token verifies them.
    reg = Client(base)
    status, _, body = submit(reg, '/auth/register.php', '/auth/register.php', {
        'name': 'Verify Person', 'email': 'a-verify@example.test', 'password': 'Verify-Pass-123', 'confirm_password': 'Verify-Pass-123'})
    new_id = sql("SELECT id FROM users WHERE email='a-verify@example.test' AND email_verified_at IS NULL")
    # Sign-up answers with the form again (200) or redirects to the "check your email" step (303).
    check('FR-02 registration creates an unverified customer account', status in (200, 303) and new_id != ''
          and sql(f"SELECT role FROM users WHERE id={new_id}") == 'customer')
    status, _, body = reg.request('/auth/login.php', {'csrf_token': reg.token('/auth/login.php'),
                                                      'email': 'a-verify@example.test', 'password': 'Verify-Pass-123'})
    check('FR-02 an unverified account cannot sign in', status == 200 and b'verify your email' in body)
    import hashlib, secrets
    expired, good = secrets.token_hex(32), secrets.token_hex(32)
    sql(f"INSERT INTO email_verification_tokens(user_id,token_hash,expires_at) VALUES "
        f"({new_id},'{hashlib.sha256(expired.encode()).hexdigest()}',UTC_TIMESTAMP() - INTERVAL 1 MINUTE),"
        f"({new_id},'{hashlib.sha256(good.encode()).hexdigest()}',UTC_TIMESTAMP() + INTERVAL 1 DAY)")
    check('FR-02 an expired verification link is refused', b'invalid or has expired' in Client(base).request(f'/auth/verify_email.php?token={expired}')[2]
          and sql(f"SELECT email_verified_at IS NULL FROM users WHERE id={new_id}") == '1')
    check('FR-02 a valid verification link verifies the account', b'Your email is verified' in Client(base).request(f'/auth/verify_email.php?token={good}')[2]
          and sql(f"SELECT email_verified_at IS NOT NULL FROM users WHERE id={new_id}") == '1')
    verified_at = sql(f'SELECT email_verified_at FROM users WHERE id={new_id}')
    # A used link (often opened first by a mail scanner) only reports "already verified"; it does nothing again.
    check('FR-02 a verification link works only once (reuse just reports already verified)',
          b'already verified' in Client(base).request(f'/auth/verify_email.php?token={good}')[2]
          and sql(f'SELECT email_verified_at FROM users WHERE id={new_id}') == verified_at)
    status, _, _ = reg.request('/auth/login.php', {'csrf_token': reg.token('/auth/login.php'),
                                                   'email': 'a-verify@example.test', 'password': 'Verify-Pass-123'})
    check('FR-02 the verified account can sign in', status == 302)

    # FR-03 account linking needs a signed-in user, CSRF, the password and a valid Google credential.
    status, _, _ = Client(base).request('/auth/google_link.php', {'csrf_token': 'x', 'password': password, 'credential': 'x'})
    check('FR-03 linking refuses a visitor who is not signed in', status == 401)
    link_token = owner.token('/profile.php')
    forged = b64({'alg': 'none', 'typ': 'JWT'}) + '.' + b64(dict(claims, email='a-owner@example.test')) + '.'
    status, _, _ = owner.request('/auth/google_link.php', {'csrf_token': link_token, 'password': password, 'credential': forged})
    check('FR-03 linking refuses a forged Google credential even with the right password',
          status == 401 and sql('SELECT google_subject IS NULL FROM users WHERE id=101') == '1')
    status, _, _ = owner.request('/auth/google_link.php', {'csrf_token': link_token, 'password': '', 'credential': forged})
    check('FR-03 linking requires the account password', status == 400 and sql('SELECT google_subject IS NULL FROM users WHERE id=101') == '1')

    # FR-08 / NFR-03 invitations by exact verified-customer email, owner only.
    def invite(client, email, role):
        return submit(client, view, '/customer/trips/invite.php', {'email': email, 'role': role})
    for name, role in [('a-editor', 'editor'), ('a-commenter', 'commenter'), ('a-viewer', 'viewer')]:
        invite(owner, f'{name}@example.test', role)
    check('FR-08 owner invites members by exact email with a chosen role',
          sql(f"SELECT GROUP_CONCAT(CONCAT(invitee_id,':',role,':',status) ORDER BY invitee_id) FROM trip_invitations WHERE trip_id={T}")
          == '102:editor:pending,103:commenter:pending,104:viewer:pending')
    sql("INSERT INTO users(id,name,email,password_hash,email_verified_at,role) VALUES "
        f"(126,'a-unverified','a-unverified@example.test','{pw_hash}',NULL,'customer'),(127,'a-staffer','a-staffer@example.test','{pw_hash}',UTC_TIMESTAMP(),'staff')")
    outcomes = []
    for email in ['nobody-at-all@example.test', 'a-unverified@example.test', 'a-staffer@example.test', 'A-EDITOR@example.test ']:
        status, _, body = invite(owner, email, 'viewer')
        outcomes.append(status)
    check('NFR-03 unknown, unverified and staff emails create no invitation and reveal no directory',
          sql(f"SELECT COUNT(*) FROM trip_invitations WHERE trip_id={T}") == '3' and b'trip-search' not in owner.request(view)[2]
          and sql(f"SELECT COUNT(*) FROM trip_invitations WHERE invitee_id IN (126,127)") == '0')
    check('FR-09 one invitation per trip and invitee (repeat invite keeps one row)',
          sql(f"SELECT COUNT(*) FROM trip_invitations WHERE trip_id={T} AND invitee_id=102") == '1')

    # FR-10 / FR-30 / FR-11 responses, notifications and the dashboard.
    editor, commenter, viewer, stranger = login('a-editor'), login('a-commenter'), login('a-viewer'), login('a-stranger')
    check('FR-10 an invited user cannot open the trip before accepting', editor.request(view)[0] == 404)
    check('FR-11 dashboard shows a pending invitation separately with accept and decline',
          find_form(editor.request('/customer/dashboard.php')[2], 'respond_invitation.php', button=('decision', 'accept')) is not None)
    notes_page = page_text(editor, '/customer/notifications.php?filter=all')
    note_id = sql(f"SELECT id FROM notifications WHERE user_id=102 AND invitation_id IS NOT NULL ORDER BY id DESC LIMIT 1")
    check('FR-30 the invitee gets an in-app invitation notification', note_id != '' and 'You have a pending trip invitation.' in notes_page)
    submit(editor, '/customer/notifications.php', '/customer/notification_action.php', has={'action': 'read', 'notification_id': note_id})
    check('FR-30 a notification can be marked read', sql(f'SELECT read_at IS NOT NULL FROM notifications WHERE id={note_id}') == '1')
    submit(editor, '/customer/notifications.php?filter=all', '/customer/notification_action.php', has={'action': 'dismiss', 'notification_id': note_id})
    check('FR-30 a notification can be dismissed', sql(f'SELECT dismissed_at IS NOT NULL FROM notifications WHERE id={note_id}') == '1')
    for client in (editor, commenter, viewer):
        submit(client, '/customer/dashboard.php', '/customer/trips/respond_invitation.php', button=('decision', 'accept'))
    check('FR-10 accepting an invitation adds the member with the invited role',
          sql(f"SELECT GROUP_CONCAT(CONCAT(user_id,':',role) ORDER BY user_id) FROM trip_memberships WHERE trip_id={T}")
          == '101:owner,102:editor,103:commenter,104:viewer'
          and sql(f"SELECT COUNT(*) FROM trip_invitations WHERE trip_id={T} AND status='accepted'") == '3')
    invite(owner, 'a-stranger@example.test', 'viewer')
    submit(stranger, '/customer/dashboard.php', '/customer/trips/respond_invitation.php', button=('decision', 'decline'))
    check('FR-10 declining leaves the user outside the trip',
          sql(f"SELECT status FROM trip_invitations WHERE trip_id={T} AND invitee_id=105") == 'declined'
          and stranger.request(view)[0] == 404)
    check('FR-11 dashboard lists the trip for the owner and as shared for a member',
          'Acceptance Trip' in page_text(owner, '/customer/dashboard.php') and 'Acceptance Trip' in page_text(editor, '/customer/dashboard.php')
          and 'id="trip-search"' in page_text(owner, '/customer/dashboard.php')
          and 'id="trip-status-filter"' in page_text(owner, '/customer/dashboard.php') and 'id="trip-sort"' in page_text(owner, '/customer/dashboard.php'))
    status, _, _ = invite(editor, 'a-stranger@example.test', 'viewer') if find_form(editor.request(view)[2], 'invite.php') else (403, None, b'')
    forged_invite = editor.request('/customer/trips/invite.php', {'csrf_token': editor.token(view), 'trip_id': T,
                                                                  'email': 'a-stranger@example.test', 'role': 'editor'})
    check('FR-08 only the owner can invite (editor has no form and a forged post is refused)',
          find_form(editor.request(view)[2], 'invite.php') is None and forged_invite[0] in (403, 404)
          and sql(f"SELECT status FROM trip_invitations WHERE trip_id={T} AND invitee_id=105") == 'declined')
    # FR-19 itinerary: add, edit, reorder, complete, reopen, delete.
    def add_item(client, title, date, start, end, cost='0', location=''):
        return submit(client, view, '/customer/trips/itinerary_add.php', {
            'title': title, 'item_date': date, 'item_time': start, 'end_time': end, 'location': location,
            'category': 'sightseeing', 'estimated_cost': cost, 'actual_cost': ''})
    add_item(owner, 'Museum visit', '2027-05-02', '09:00', '11:00', '500', 'Cebu Museum')
    add_item(editor, 'Lunch at the market', '2027-05-02', '10:30', '12:00', '300')
    item = lambda title: sql(f"SELECT id FROM itinerary_items WHERE trip_id={T} AND title='{title}'")
    museum, lunch = item('Museum visit'), item('Lunch at the market')
    check('FR-19 owner and editor add activities with date, times, place, category and cost',
          museum != '' and lunch != '' and sql(f"SELECT CONCAT_WS('|',item_date,item_time,end_time,location,category,estimated_cost) FROM itinerary_items WHERE id={museum}")
          == '2027-05-02|09:00:00|11:00:00|Cebu Museum|sightseeing|500.00')
    status, _, _ = submit(editor, f'/customer/trips/itinerary_edit.php?id={museum}', '/customer/trips/itinerary_edit.php',
                          {'title': 'Museum and gallery visit', 'notes': 'Bring student ID'})
    check('FR-19 editor edits an activity', status == 302 and sql(f'SELECT title FROM itinerary_items WHERE id={museum}') == 'Museum and gallery visit')
    # FR-16 shared records: the viewer sees the editor's saved change on the next load.
    check('FR-16 another member sees the saved change on the next page load', 'Museum and gallery visit' in page_text(viewer, view))
    # FR-20 schedule rules: outside the trip dates is refused, overlaps are warned.
    status, _, body = add_item(owner, 'Too late activity', '2027-06-01', '09:00', '10:00')
    check('FR-20 an activity outside the trip dates is refused',
          sql(f"SELECT COUNT(*) FROM itinerary_items WHERE trip_id={T} AND title='Too late activity'") == '0')
    check('FR-20 overlapping activities show a schedule warning', 'Overlaps with' in page_text(owner, view))
    order_before = sql(f'SELECT GROUP_CONCAT(id ORDER BY sort_order, id) FROM itinerary_items WHERE trip_id={T} AND item_date=\'2027-05-02\'')
    submit(owner, view, '/customer/trips/itinerary_action.php', has={'item_id': order_before.split(',')[-1], 'action': 'move_up'})
    order_after = sql(f'SELECT GROUP_CONCAT(id ORDER BY sort_order, id) FROM itinerary_items WHERE trip_id={T} AND item_date=\'2027-05-02\'')
    check('FR-19 activities can be reordered', order_after == ','.join(reversed(order_before.split(','))))
    submit(editor, view, '/customer/trips/itinerary_action.php', has={'item_id': lunch, 'action': 'complete'})
    check('FR-19 an activity can be marked complete', sql(f'SELECT completed_at IS NOT NULL FROM itinerary_items WHERE id={lunch}') == '1')
    submit(editor, view, '/customer/trips/itinerary_action.php', has={'item_id': lunch, 'action': 'reopen'})
    check('FR-19 a completed activity can be reopened', sql(f'SELECT completed_at IS NULL FROM itinerary_items WHERE id={lunch}') == '1')

    # FR-12 / FR-17 trip permissions on feedback and edits.
    status, _, _ = submit(commenter, view, '/customer/trips/item_feedback.php', {'body': 'Can we start at 10?'}, has={'item_id': museum, 'action': 'comment'})
    submit(commenter, view, '/customer/trips/item_feedback.php', has={'item_id': museum, 'action': 'vote', 'vote': 'up'})
    check('FR-12 a Commenter can comment and vote on activities',
          sql(f"SELECT COUNT(*) FROM itinerary_item_comments WHERE itinerary_item_id={museum} AND user_id=103") == '1'
          and sql(f"SELECT vote FROM itinerary_item_votes WHERE itinerary_item_id={museum} AND user_id=103") == '1')
    viewer_page = viewer.request(view)[2]
    forged_comment = viewer.request('/customer/trips/item_feedback.php', {'csrf_token': viewer.token(view), 'trip_id': T,
                                                                          'item_id': museum, 'action': 'comment', 'body': 'Viewer comment'})
    check('FR-12 a Viewer has no feedback or edit controls and a forged comment is refused',
          find_form(viewer_page, 'item_feedback.php') is None and find_form(viewer_page, 'itinerary_add.php') is None
          and forged_comment[0] in (403, 404) and sql(f"SELECT COUNT(*) FROM itinerary_item_comments WHERE user_id=104") == '0')
    forged_add = commenter.request('/customer/trips/itinerary_add.php', {'csrf_token': commenter.token(view), 'trip_id': T,
                                                                         'title': 'Commenter activity', 'item_date': '2027-05-03'})
    check('FR-12 a Commenter cannot add activities', forged_add[0] in (403, 404)
          and sql(f"SELECT COUNT(*) FROM itinerary_items WHERE title='Commenter activity'") == '0')

    # FR-22 budget and FR-26 progress shown on the trip page.
    trip_page = page_text(owner, view)
    check('FR-22 the trip page compares the budget with planned spending',
          'Planned across itinerary' in trip_page and '20,000' in trip_page and '800' in trip_page)
    check('FR-26 progress shows separate counts with an explanation, not one score',
          'Progress' in trip_page and 'Expense shares settled' in trip_page)

    # FR-18 history records changes and members can read it.
    history = page_text(viewer, f'/customer/trips/history.php?id={T}')
    check('FR-18 trip history records invitations, membership and activity changes and is visible to members',
          'Museum and gallery visit' in history and int(sql(f'SELECT COUNT(*) FROM trip_activity_log WHERE trip_id={T}')) >= 6)

    # FR-13 member management by the owner.
    submit(owner, view, '/customer/trips/member_action.php', {'role': 'commenter'}, has={'member_id': '104', 'action': 'change_role'})
    check('FR-13 owner changes a member role', sql(f'SELECT role FROM trip_memberships WHERE trip_id={T} AND user_id=104') == 'commenter')
    submit(owner, view, '/customer/trips/member_action.php', {'role': 'viewer'}, has={'member_id': '104', 'action': 'change_role'})
    submit(owner, view, '/customer/trips/member_action.php', has={'member_id': '102', 'action': 'transfer'})
    check('FR-13 ownership transfer keeps exactly one owner',
          sql(f"SELECT GROUP_CONCAT(CONCAT(user_id,':',role) ORDER BY user_id) FROM trip_memberships WHERE trip_id={T} AND role='owner'") == '102:owner'
          and sql(f'SELECT user_id FROM trips WHERE id={T}') == '102')
    submit(editor, view, '/customer/trips/member_action.php', has={'member_id': '101', 'action': 'transfer'})
    check('FR-13 the new owner can transfer ownership back',
          sql(f"SELECT user_id FROM trip_memberships WHERE trip_id={T} AND role='owner'") == '101' and sql(f'SELECT user_id FROM trips WHERE id={T}') == '101')
    invite(owner, 'a-stranger@example.test', 'viewer')
    revoke = find_form(owner.request(view)[2], 'member_action.php', has={'action': 'revoke_invite'})
    if revoke:
        owner.request('/customer/trips/member_action.php', revoke['fields'])
    check('FR-13 owner revokes a pending invitation',
          sql(f"SELECT status FROM trip_invitations WHERE trip_id={T} AND invitee_id=105") == 'revoked')
    submit(owner, view, '/customer/trips/member_action.php', has={'member_id': '103', 'action': 'remove'})
    check('FR-13 owner removes a member, who then loses access',
          sql(f'SELECT COUNT(*) FROM trip_memberships WHERE trip_id={T} AND user_id=103') == '0' and commenter.request(view)[0] == 404)
    # FR-14 a non-owner member leaves without affecting the trip.
    submit(viewer, view, '/customer/trips/member_action.php', has={'action': 'leave'})
    check('FR-14 a member leaves and the trip and other members stay',
          sql(f'SELECT COUNT(*) FROM trip_memberships WHERE trip_id={T} AND user_id=104') == '0'
          and sql(f'SELECT COUNT(*) FROM trip_memberships WHERE trip_id={T}') == '2' and viewer.request(view)[0] == 404
          and sql(f'SELECT COUNT(*) FROM trips WHERE id={T}') == '1')

    # FR-06 trip management and FR-07 validation.
    edit_page = f'/customer/trips/edit.php?id={T}'
    status, _, _ = submit(owner, edit_page, '/customer/trips/edit.php', {'notes': 'Edited notes', 'budget_amount': '25000'})
    check('FR-06 owner edits trip details', status == 302
          and sql(f"SELECT CONCAT(notes,'|',budget_amount) FROM trips WHERE id={T}") == 'Edited notes|25000.00')
    submit(owner, edit_page, '/customer/trips/edit.php', {'start_date': '2027-05-09', 'end_date': '2027-05-01'})
    check('FR-07 an end date before the start date is refused',
          sql(f"SELECT CONCAT(start_date,'|',end_date) FROM trips WHERE id={T}") == '2027-05-01|2027-05-04')
    submit(owner, edit_page, '/customer/trips/edit.php', {'budget_currency': 'XXX', 'time_zone': 'Mars/Base'})
    check('FR-07 an unknown currency or time zone is refused',
          sql(f"SELECT CONCAT(budget_currency,'|',time_zone) FROM trips WHERE id={T}") == 'PHP|Asia/Manila')
    forged_edit = stranger.request(edit_page, {'csrf_token': stranger.token('/customer/dashboard.php'), 'id': T, 'name': 'Hijacked',
                                               'destination': 'x', 'start_date': '2027-05-01', 'end_date': '2027-05-04', 'status': 'planning',
                                               'budget_currency': 'PHP', 'budget_amount': '1', 'time_zone': 'Asia/Manila', 'notes': ''})
    check('FR-07 trip ownership is checked on the server (a non-member cannot open or edit)',
          stranger.request(view)[0] == 404 and forged_edit[0] in (403, 404) and sql(f'SELECT name FROM trips WHERE id={T}') == 'Acceptance Trip')
    submit(owner, view, '/customer/trips/archive.php', has={'action': 'archive'})
    check('FR-06 archiving moves the trip to Archived without deleting it',
          sql(f'SELECT archived_at IS NOT NULL FROM trips WHERE id={T}') == '1'
          and 'Acceptance Trip' not in page_text(owner, '/customer/dashboard.php')
          and 'Acceptance Trip' in page_text(owner, '/customer/dashboard.php?archived=1'))
    submit(owner, view, '/customer/trips/archive.php', has={'action': 'restore'})
    check('FR-06 an archived trip can be restored', sql(f'SELECT archived_at IS NULL FROM trips WHERE id={T}') == '1')
    status, _, _ = submit(owner, view, '/customer/trips/delete_itinerary.php', has={'id': lunch})
    check('FR-19 an activity can be deleted', sql(f'SELECT COUNT(*) FROM itinerary_items WHERE id={lunch}') == '0')

    # FR-15 share links: view-only and join links, expiry choice, revocation.
    links_page = f'/customer/trips/share_links.php?id={T}'

    def make_link(kind):
        submit(owner, links_page, '/customer/trips/share_action.php', {'kind': kind, 'days': '1', 'publish': '1'}, has={'action': 'create'})
        found = re.search(r'/public/share\.php#([0-9a-f]{64})', page_text(owner, links_page))
        assert found, 'no share link shown'
        return found[1]
    view_token, join_token = make_link('view'), make_link('join')
    visitor = Client(base)
    share_csrf = re.search(rb'name="csrf-token" content="([^"]+)"', visitor.request('/public/share.php')[2])[1].decode()
    status, _, body = visitor.request('/public/share_resolve.php', {'csrf_token': share_csrf, 'token': view_token})
    shared = json.loads(body) if status == 200 else {}
    titles = [a.get('title') for a in shared.get('activities', [])]
    check('FR-15 a view-only link shows the itinerary to a signed-out visitor without private details',
          status == 200 and shared.get('kind') == 'view' and 'Museum and gallery visit' in titles
          and b'Edited notes' not in body and b'Bring student ID' not in body and b'a-owner' not in body and b'500' not in body)
    check('FR-15 links expire after the chosen 1 or 7 days',
          sql(f"SELECT COUNT(*) FROM trip_share_links WHERE trip_id={T} AND expires_at BETWEEN UTC_TIMESTAMP() + INTERVAL 23 HOUR AND UTC_TIMESTAMP() + INTERVAL 25 HOUR") == '2')
    join_csrf = re.search(rb'name="csrf-token" content="([^"]+)"', stranger.request('/public/share.php')[2])[1].decode()
    status, _, _ = stranger.request('/customer/trips/share_join.php', {'csrf_token': join_csrf, 'token': join_token})
    check('FR-15 a join link adds a signed-in customer as a Viewer',
          sql(f'SELECT role FROM trip_memberships WHERE trip_id={T} AND user_id=105') == 'viewer' and stranger.request(view)[0] == 200)
    link_id = sql(f"SELECT id FROM trip_share_links WHERE trip_id={T} AND kind='view' ORDER BY id DESC LIMIT 1")
    submit(owner, links_page, '/customer/trips/share_action.php', has={'action': 'revoke', 'link_id': link_id})
    status, _, _ = visitor.request('/public/share_resolve.php', {'csrf_token': share_csrf, 'token': view_token})
    check('FR-15 a revoked link stops working', status == 404)

    # FR-21 locations and FR-27 maps (Geoapify replaced by a local stub).
    places = f'/customer/trips/places.php?id={T}'
    submit(owner, places, '/customer/trips/place_action.php', {'name': 'Magellan Cross', 'address': 'Plaza Sugbo, Cebu City',
                                                               'latitude': '10.2934', 'longitude': '123.902', 'category': 'sightseeing'},
           has={'action': 'create', 'source': 'manual'})
    cross = sql(f"SELECT id FROM trip_places WHERE trip_id={T} AND name='Magellan Cross'")
    check('FR-21 a place is saved with address, coordinates and category',
          cross != '' and sql(f"SELECT CONCAT_WS('|',address,ROUND(latitude,4),ROUND(longitude,3),category) FROM trip_places WHERE id={cross}")
          == 'Plaza Sugbo, Cebu City|10.2934|123.902|sightseeing')
    status, _, body = owner.request('/customer/trips/place_search.php', {'csrf_token': owner.token(places), 'trip_id': T, 'mode': 'text', 'q': 'beach'})
    results = json.loads(body).get('results', []) if status == 200 else []
    check('FR-21 place search returns provider results', status == 200 and any(r.get('name') == 'Stub Beach' for r in results))
    time.sleep(1.2)   # place search allows one lookup per second per account
    status, _, body = owner.request('/customer/trips/place_search.php', {'csrf_token': owner.token(places), 'trip_id': T,
                                                                         'mode': 'nearby', 'place_id': cross, 'category': 'food'})
    check('FR-27 nearby search returns points of interest around a saved place', status == 200 and json.loads(body).get('ok') is True)
    submit(owner, places, '/customer/trips/place_action.php', {'place_id': cross}, has={'action': 'link_item', 'item_id': museum})
    check('FR-21 a saved place can be linked to an activity', sql(f'SELECT place_id FROM itinerary_items WHERE id={museum}') == cross)
    places_page = page_text(owner, places)
    check('FR-27 the places page loads the Leaflet/OpenStreetMap map and directions links',
          'leaflet@1.9.4/dist/leaflet.js' in places_page and 'openstreetmap.org/directions' in places_page and 'Magellan Cross' in places_page)
    time.sleep(1.2)
    status, _, body = owner.request('/customer/trips/place_search.php', {'csrf_token': owner.token(places), 'trip_id': T, 'mode': 'text', 'q': 'stubfail'})
    check('NFR-11 a map provider failure gives a clear message and the trip still works',
          status != 200 and b'unavailable' in body.lower() and owner.request(view)[0] == 200)

    # FR-24 references and private documents; NFR-06 upload checks.
    refs = f'/customer/trips/references.php?id={T}'
    submit(owner, refs, '/customer/trips/reference_action.php', {'title': 'Ferry tickets', 'kind': 'transport', 'status': 'confirmed',
                                                                 'provider': 'Island Ferry', 'confirmation_code': 'FERRY-77',
                                                                 'visibility': 'members'}, has={'action': 'create'})
    ref = sql(f"SELECT id FROM trip_references WHERE trip_id={T} AND title='Ferry tickets'")
    check('FR-24 a booking reference is saved with provider, code, status and visibility',
          ref != '' and sql(f"SELECT CONCAT_WS('|',kind,provider,confirmation_code,status,visibility) FROM trip_references WHERE id={ref}")
          == 'transport|Island Ferry|FERRY-77|confirmed|members')

    def upload(client, filename, content, ctype):
        import secrets as _s
        import urllib.error
        import urllib.request
        form = find_form(client.request(refs)[2], 'document_action.php', has={'action': 'upload', 'reference_id': ref})
        assert form is not None, 'no upload form'
        boundary = 'teboundary' + _s.token_hex(8)
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in form['fields'].items()]
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="{filename}"\r\n'
                     f'Content-Type: {ctype}\r\n\r\n'.encode() + content + b'\r\n')
        parts.append(f'--{boundary}--\r\n'.encode())
        request = urllib.request.Request(base + form['action'], data=b''.join(parts),
                                         headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
        try:
            response = client.opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status
    pdf = b'%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n'
    docs = lambda: sql(f"SELECT COUNT(*) FROM trip_documents WHERE reference_id={ref} AND state='ready'")
    upload(owner, 'ferry.pdf', pdf, 'application/pdf')
    check('FR-24 a PDF attachment uploads to private storage', docs() == '1')
    doc = sql(f"SELECT id FROM trip_documents WHERE reference_id={ref} AND state='ready' LIMIT 1")
    status, headers, body = editor.request(f'/customer/trips/document_download.php?id={doc}')
    check('FR-24 a member downloads the attachment and gets the same bytes', status == 200 and body == pdf
          and 'attachment' in (headers.get('Content-Disposition') or ''))
    check('FR-24 a non-member cannot download the attachment', commenter.request(f'/customer/trips/document_download.php?id={doc}')[0] == 404)
    upload(owner, 'fake.pdf', b'This is plain text pretending to be a PDF', 'application/pdf')
    upload(owner, 'script.php', b'<?php echo 1;', 'application/pdf')
    all_docs = lambda: sql(f"SELECT COUNT(*) FROM trip_documents WHERE reference_id={ref}")
    check('NFR-06 a file whose content is not a real PDF or image is refused before storage', docs() == '1' and all_docs() == '1')
    upload(owner, 'large.pdf', b'%PDF-1.4\n' + b'0' * (2 * 1024 * 1024 + 10), 'application/pdf')
    check('NFR-06 a file over 2 MB is refused', docs() == '1' and all_docs() == '1')
    check('NFR-06 stored object keys are random 64-character values, not file names',
          re.fullmatch(r'[0-9a-f]{64}', sql(f'SELECT object_key FROM trip_documents WHERE id={doc}')) is not None)

    # FR-25 reminders: custom and automatic, delivered by the scheduled job.
    reminders_page = f'/customer/trips/reminders.php?id={T}'
    submit(owner, reminders_page, '/customer/trips/reminder_action.php', {'title': 'Pack passports', 'due_local': '2027-04-30T09:00'},
           has={'action': 'create'})
    reminder = sql(f"SELECT id FROM trip_reminders WHERE trip_id={T} AND title='Pack passports' AND user_id=101")
    check('FR-25 a custom reminder is saved in the trip time zone',
          reminder != '' and sql(f'SELECT due_at FROM trip_reminders WHERE id={reminder}') == '2027-04-30 01:00:00')
    sql(f'UPDATE trip_reminders SET due_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id={reminder}')
    status, _, _ = Client(base).request('/jobs/reminders.php', {}, headers={'X-Reminder-Key': 'wrong-key'})
    check('FR-25 the reminder job refuses a wrong key', status == 403)
    # A trip happening now, with an activity in the next 48 hours, gets an automatic reminder.
    sql("INSERT INTO trips(id,user_id,name,destination,start_date,end_date,status,time_zone,budget_currency) VALUES "
        "(150,101,'Soon Trip','Manila',UTC_DATE(),UTC_DATE() + INTERVAL 3 DAY,'confirmed','UTC','PHP');"
        "INSERT INTO trip_memberships(trip_id,user_id,role) VALUES (150,101,'owner');"
        "INSERT INTO itinerary_items(trip_id,item_date,item_time,end_time,title,category) VALUES "
        "(150,UTC_DATE() + INTERVAL 1 DAY,'10:00','11:00','Soon activity','activity')")
    status, _, body = Client(base).request('/jobs/reminders.php', {}, headers={'X-Reminder-Key': ctx['reminder_secret']})
    check('FR-25 the scheduled job delivers a due reminder in-app',
          status == 200 and sql(f'SELECT in_app_delivered_at IS NOT NULL FROM trip_reminders WHERE id={reminder}') == '1'
          and sql(f'SELECT COUNT(*) FROM notifications WHERE user_id=101 AND reminder_id={reminder}') == '1')
    check('FR-25 the job adds an automatic reminder before an upcoming timed activity',
          sql("SELECT COUNT(*) FROM trip_reminders r JOIN itinerary_items i ON i.id = r.itinerary_item_id "
              "WHERE r.trip_id=150 AND i.title='Soon activity'") == '1')
    submit(owner, reminders_page, '/customer/trips/reminder_action.php', has={'action': 'acknowledge', 'reminder_id': reminder})
    check('FR-25 a reminder can be acknowledged', sql(f'SELECT acknowledged_at IS NOT NULL FROM trip_reminders WHERE id={reminder}') == '1')

    # FR-28 planning AI sends trip context only (the AI service is a local stub).
    before = len(ctx['plan_payloads']())
    submit(owner, view, '/customer/trips/plan_review.php', has={'action': 'review'})
    sent = ctx['plan_payloads']()[before:]
    text = json.dumps(sent)
    check('FR-28 the planning review sends the trip plan but no notes, comments, references, expenses or member details',
          len(sent) == 1 and 'Museum and gallery visit' in text
          and all(secret not in text for secret in ['Edited notes', 'Bring student ID', 'Can we start at 10?', 'FERRY-77',
                                                    'a-editor@example.test', 'a-owner@example.test', 'Pack passports']))

    # FR-33 administration.
    admin = Client(base)
    admin.request('/auth/login.php', {'csrf_token': admin.token('/auth/login.php'), 'email': 'ui-admin@example.test', 'password': password})
    admin_id = sql("SELECT id FROM users WHERE email='ui-admin@example.test'")
    sql(f"INSERT INTO users(id,name,email,password_hash,email_verified_at,role) VALUES (128,'a-removable','a-removable@example.test','{pw_hash}',UTC_TIMESTAMP(),'customer')")
    submit(admin, '/admin/dashboard.php', '/admin/update_role.php', {'role': 'staff'}, has={'user_id': '128'})
    check('FR-33 an administrator changes a user role', sql('SELECT role FROM users WHERE id=128') == 'staff')
    admin.request('/admin/update_role.php', {'csrf_token': admin.token('/admin/dashboard.php'), 'user_id': admin_id, 'role': 'customer'})
    check('FR-33 an administrator cannot change their own role', sql(f'SELECT role FROM users WHERE id={admin_id}') == 'admin')
    submit(admin, '/admin/dashboard.php', '/admin/delete_user.php', has={'user_id': '128'})
    check('FR-33 an administrator deletes a user account', sql('SELECT COUNT(*) FROM users WHERE id=128') == '0')
    staff_client = Client(base)
    staff_client.request('/auth/login.php', {'csrf_token': staff_client.token('/auth/login.php'), 'email': 'ui-staff@example.test', 'password': password})
    check('FR-33 staff and customers cannot open administration', staff_client.request('/admin/dashboard.php')[0] == 403
          and owner.request('/admin/dashboard.php')[0] == 403)

    # FR-36 public information page; NFR-21 AI transparency; NFR-14 usability cues.
    status, _, body = Client(base).request('/public/information.php')
    info = body.decode('utf-8', 'replace')
    check('FR-36 the information page is public and covers terms, privacy, AI and third-party services',
          status == 200 and all(h in info for h in ['Terms of use', 'Privacy', 'AI disclaimer', 'Third-party services']))
    check('NFR-21 AI output is labelled, disclaimed, and changes nothing until the user applies it',
          'AI can make mistakes' in page_text(owner, '/customer/dashboard.php')
          and 'Nothing changes until you add or apply a suggestion.' in page_text(owner, view) and 'AI disclaimer' in info)
    invite(owner, 'nobody-notice@example.test', 'viewer')
    check("NFR-14 pages show the member's role and a clear notice after an action",
          'Your role: <strong>Editor</strong>' in page_text(editor, view) and 'No invitation was created.' in page_text(owner, view))

    # NFR-03 lookup limit: at most 20 email lookups per account per hour.
    for n in range(25):
        status, _, body = invite(owner, f'nobody-{n}@example.test', 'viewer')
        if b'Invitation limit reached' in body:
            break
    check('NFR-03 invitation lookups are limited to 20 per account per hour', b'Invitation limit reached' in body)

    # FR-06 delete, and NFR-07 data integrity: deleting a trip removes its dependent rows.
    submit(owner, '/customer/trips/view.php?id=150', '/customer/trips/delete.php', has={'id': '150'})
    check('FR-06 the owner deletes a trip and its members, activities and reminders go with it',
          sql('SELECT COUNT(*) FROM trips WHERE id=150') == '0'
          and sql('SELECT COUNT(*) FROM trip_memberships WHERE trip_id=150') == '0'
          and sql('SELECT COUNT(*) FROM itinerary_items WHERE trip_id=150') == '0'
          and sql('SELECT COUNT(*) FROM trip_reminders WHERE trip_id=150') == '0')

    ctx['acceptance'] = {'owner': owner, 'editor': editor, 'commenter': commenter, 'viewer': viewer, 'stranger': stranger}
    return ctx
