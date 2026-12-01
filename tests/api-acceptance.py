#!/usr/bin/env python3
"""REST API acceptance test against tests/docker-compose.yml.

Usage: python3 tests/api-acceptance.py http://localhost:8080 apppw.txt
apppw.txt lines: "<login> <application password>" for admin, alice (subscriber), bob (author).
"""
import base64
import json
import sys
import urllib.error
import urllib.request

BASE = sys.argv[1].rstrip('/') + '/wp-json/wpsitechat/v1/'
CREDS = dict(line.split(' ', 1) for line in open(sys.argv[2]).read().split('\n') if line.strip())
FAILS = []


def call(user, method, path, data=None, raw=None, ctype=None):
    headers = {}
    if user:
        token = base64.b64encode(('%s:%s' % (user, CREDS[user].strip())).encode()).decode()
        headers['Authorization'] = 'Basic ' + token
    body = None
    if data is not None:
        body = json.dumps(data).encode()
        headers['Content-Type'] = 'application/json'
    if raw is not None:
        body, headers['Content-Type'] = raw, ctype
    req = urllib.request.Request(BASE + path, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req) as r:
            return r.status, json.loads(r.read() or 'null')
    except urllib.error.HTTPError as e:
        txt = e.read()
        try:
            return e.code, json.loads(txt)
        except ValueError:
            return e.code, txt.decode(errors='replace')[:300]


def check(name, cond, info=''):
    print(('PASS ' if cond else 'FAIL ') + name + ('' if cond else '  -> ' + str(info)[:400]))
    if not cond:
        FAILS.append(name)


s, r = call(None, 'GET', 'poll')
check('guest is rejected', s in (401, 403), s)

s, me = call('alice', 'GET', 'me')
check('me', s == 200 and me.get('name'), me)
alice = me['id']
bob = call('bob', 'GET', 'me')[1]['id']
admin = call('admin', 'GET', 'me')[1]['id']

s, conv = call('alice', 'GET', 'conversations')
check('conversation list has SD-ON first', s == 200 and conv and conv[0]['type'] == 'global', conv)
gid = conv[0]['id']

s, r = call('alice', 'DELETE', 'conversations/%d/participants/%d' % (gid, alice))
check('cannot leave SD-ON', s >= 400, (s, r))

s, m = call('alice', 'POST', 'messages', {'conversation_id': gid, 'body': 'Hello **world** <script>alert(1)</script> https://wordpress.org', 'client_id': 'c1'})
check('send to SD-ON', s in (200, 201) and m.get('id'), (s, m))
check('body is kept as plain text (escaped on render)', m.get('body', '').startswith('Hello **world**'), m)
mid = m.get('id')

s, p = call('bob', 'GET', 'poll?since=0&open=%d:0:0' % gid)
check('bob polls and gets message', s == 200 and 'conversations' in p, (s, p))

s, h = call('bob', 'GET', 'conversations/%d/messages' % gid)
check('history', s == 200 and any(x['id'] == mid for x in (h.get('messages') if isinstance(h, dict) else h)), (s, h))

s, r = call('bob', 'POST', 'messages/%d' % mid, {'body': 'hack'})
check('bob cannot edit alice message', s in (403, 404), (s, r))
s, r = call('alice', 'POST', 'messages/%d' % mid, {'body': 'Hello edited'})
check('alice edits own message', s == 200 and r.get('edited'), (s, r))

s, d = call('alice', 'POST', 'conversations', {'type': 'direct', 'user_id': bob})
check('create direct', s in (200, 201) and d.get('type') == 'direct', (s, d))
did = d.get('id')
s, d2 = call('alice', 'POST', 'conversations', {'type': 'direct', 'user_id': bob})
check('direct is idempotent', d2.get('id') == did, d2)

s, g = call('bob', 'POST', 'conversations', {'type': 'group', 'title': 'Team', 'members': [alice]})
check('create group', s in (200, 201) and g.get('type') == 'group', (s, g))
grp = g.get('id')
s, r = call('alice', 'POST', 'conversations/%d' % grp, {'title': 'Pwn'})
check('member cannot rename group', s in (403, 404), (s, r))
s, r = call('admin', 'GET', 'conversations/%d/messages' % did)
check('non-participant cannot read direct', s in (403, 404), (s, r))

s, r = call('alice', 'POST', 'messages', {'conversation_id': did, 'body': 'privet'})
check('send direct', s in (200, 201), (s, r))
s, r = call('bob', 'POST', 'conversations/%d/read' % did, {'message_id': r.get('id')})
check('mark read', s == 200, (s, r))
s, r = call('alice', 'POST', 'conversations/%d/typing' % did, {})
check('typing', s == 200, (s, r))

png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
boundary = 'XBOUNDARY'
def multipart(name, content, ctype):
    return (('--%s\r\nContent-Disposition: form-data; name="conversation_id"\r\n\r\n%d\r\n' % (boundary, did)).encode()
            + ('--%s\r\nContent-Disposition: form-data; name="file"; filename="%s"\r\nContent-Type: %s\r\n\r\n' % (boundary, name, ctype)).encode()
            + content + ('\r\n--%s--\r\n' % boundary).encode())
s, f = call('alice', 'POST', 'files', raw=multipart('a.png', png, 'image/png'), ctype='multipart/form-data; boundary=' + boundary)
check('upload png', s in (200, 201) and f.get('id'), (s, f))
s, r = call('alice', 'POST', 'files', raw=multipart('evil.php', b'<?php echo 1;', 'image/png'), ctype='multipart/form-data; boundary=' + boundary)
check('php upload rejected', s >= 400, (s, r))
if f.get('id'):
    s, r = call('alice', 'POST', 'messages', {'conversation_id': did, 'body': '', 'file_id': f['id']})
    check('send attachment', s in (200, 201) and r.get('file'), (s, r))

s, r = call('alice', 'GET', 'stickers')
check('stickers', s == 200 and len(r) >= 5, (s, r))
s, r = call('alice', 'GET', 'users?search=bo')
check('user search', s == 200 and any(u['id'] == bob for u in r), (s, r))

s, r = call('alice', 'POST', 'messages/%d/report' % mid, {'reason': 'Spam'})
check('cannot report own msg or ok', s in (200, 201, 400, 403), (s, r))
s, bm = call('bob', 'POST', 'messages', {'conversation_id': gid, 'body': 'spam spam'})
s, r = call('alice', 'POST', 'messages/%d/report' % bm['id'], {'reason': 'Spam'})
check('report', s in (200, 201), (s, r))
s, r = call('alice', 'GET', 'reports')
check('non-moderator cannot list reports', s in (401, 403), (s, r))
s, r = call('admin', 'GET', 'reports')
check('admin lists reports', s == 200 and len(r) >= 1, (s, r))

s, r = call('admin', 'POST', 'bans', {'user_id': bob, 'duration': '10min', 'reason': 'test'})
check('admin mutes bob', s in (200, 201), (s, r))
s, r = call('bob', 'POST', 'messages', {'conversation_id': gid, 'body': 'muted?'})
check('muted bob cannot post in SD-ON', s == 403, (s, r))
s, r = call('bob', 'GET', 'poll?since=0')
check('bob sees ban in poll', s == 200 and r.get('ban'), r)
s, r = call('alice', 'POST', 'bans', {'user_id': admin, 'duration': 'forever'})
check('alice cannot ban', s in (401, 403), (s, r))
s, r = call('admin', 'DELETE', 'bans/%d' % bob)
check('unban', s == 200, (s, r))
s, r = call('admin', 'GET', 'modlog')
check('modlog', s == 200 and len(r) >= 2, (s, r))

s, r = call('alice', 'POST', 'blocks', {'user_id': bob})
check('block', s in (200, 201), (s, r))
s, r = call('bob', 'POST', 'messages', {'conversation_id': did, 'body': 'hi'})
check('blocked user cannot send direct', s == 403, (s, r))
s, r = call('alice', 'DELETE', 'blocks/%d' % bob)
check('unblock', s == 200, (s, r))

s, r = call('alice', 'DELETE', 'messages/%d' % mid)
check('delete own message', s == 200, (s, r))
s, r = call('alice', 'POST', 'me', {'theme': 'matrix', 'sound': False})
check('save prefs', s == 200 and r.get('prefs', {}).get('theme') == 'matrix', (s, r))
s, r = call('alice', 'POST', 'messages', {'conversation_id': gid, 'body': 'x' * 100000})
check('too long rejected', s == 400, s)

print('\n%d failure(s)' % len(FAILS))
sys.exit(1 if FAILS else 0)
