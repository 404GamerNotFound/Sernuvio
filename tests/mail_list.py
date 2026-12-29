#!/usr/bin/env python3
"""Prüft deploy/sernuvio-mail-list mit nachgebautem sendmail. Schreibt nur in einen temporären Ordner."""
import email
import email.policy
import glob
import hashlib
import hmac
import json
import os
import subprocess
import sys
import tempfile

programm = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'deploy', 'sernuvio-mail-list')
t = tempfile.mkdtemp()
with open(t + '/sendmail', 'w') as f:
    f.write('#!/bin/sh\nn=$(ls %s/out | wc -l | tr -d " ")\necho "$*" > %s/out/$n.args\ncat > %s/out/$n.eml\n' % (t, t, t))
os.chmod(t + '/sendmail', 0o755)
fehler = 0
grund = {'title': 'Verein Süd', 'contact': 'chef@a.test', 'post': 'members', 'reply': 'sender', 'members': ['eins@b.test', 'zwei@c.test'], 'posters': [], 'secret': 'k' * 64, 'leave_url': 'https://p.test/list/leave?l=1'}
MAIL = ('Return-Path: <eins@b.test>\r\nDKIM-Signature: v=1;\r\n a=b\r\nFrom: =?utf-8?q?J=C3=B6rg?= <Eins@b.test>\r\nTo: team@a.test\r\nSubject: =?utf-8?q?Gr=C3=BC=C3=9Fe?=\r\n lang\r\n'
        'Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\nHallo Welt ü\r\n\r\n.\r\nEnde\r\n')


def lauf(mail=MAIL, umschlag='eins@b.test', weiter=False, **anders):
    os.makedirs(t + '/out', exist_ok=True)
    for d in glob.glob(t + '/out/*') + ([] if weiter else glob.glob(t + '/list-*')):
        os.unlink(d)
    json.dump({'team@a.test': grund | {'address': 'team@a.test'} | anders}, open(t + '/l.json', 'w'))
    r = subprocess.run([programm, umschlag, 'team@a.test'], input=mail.encode(), capture_output=True, env={'PATH': '/usr/bin:/bin:/usr/local/bin', 'SERNUVIO_LISTS': t + '/l.json', 'SERNUVIO_LISTS_STATE': t, 'SERNUVIO_LISTS_PER_DOMAIN': '5', 'SERNUVIO_LISTS_SENDMAIL': t + '/sendmail'})
    return r.returncode, [(open(d[:-4] + '.args').read().strip(), email.message_from_binary_file(open(d, 'rb'), policy=email.policy.default)) for d in sorted(glob.glob(t + '/out/*.eml'))], r.stderr.decode()


def gleich(was, soll, ist):
    global fehler
    print(('ok      ' if soll == ist else 'FEHLER  ') + was)
    if soll != ist:
        fehler += 1
        print('        erwartet:', soll, '\n        bekommen:', ist)


code, mails, text = lauf()
gleich('Jedes Mitglied bekommt eine Mail', (0, ['-i -f team-bounces@a.test -- eins@b.test', '-i -f team-bounces@a.test -- zwei@c.test'], ''), (code, [a for a, _ in mails], text))
m = mails[1][1]
gleich('Absender ist die Liste, der Name bleibt', ('Jörg (Verein Süd) <team@a.test>', 'Eins@b.test', 'Grüße lang'), (str(m['from']).replace('"', ''), m['reply-to'], m['subject']))
gleich('Keine fremde Unterschrift, keine doppelten Kopfzeilen', (None, 1, 1), (m['dkim-signature'], len(m.get_all('from')), len(m.get_all('reply-to'))))
gleich('Text unverändert', 'Hallo Welt ü\n\n.\nEnde\n', m.get_content())
s = hmac.new(b'k' * 64, b'zwei@c.test', hashlib.sha256).hexdigest()[:32]
gleich('Abmeldelink', ('<https://p.test/list/leave?l=1&m=zwei%40c.test&s=' + s + '>', 'List-Unsubscribe=One-Click'), (m['list-unsubscribe'], m['list-unsubscribe-post']))
gleich('Antworten an die Liste', 'team@a.test', lauf(reply='list')[1][0][1]['reply-to'])
fremd = MAIL.replace('Eins@b.test', 'spam@x.test')
gleich('Fremde abgewiesen', (77, 0), (lambda r: (r[0], len(r[1])))(lauf(fremd, 'spam@x.test')))
gleich('Liste für alle offen', 2, len(lauf(fremd, 'spam@x.test', post='all')[1]))
gleich('Newsletter: Mitglieder schreiben nicht', 77, lauf(post='posters')[0])
gleich('Newsletter: Ausgewählte schon', 0, lauf(post='posters', posters=['eins@b.test'])[0])
gleich('Automatische Antwort still weg', (0, 0), (lambda r: (r[0], len(r[1])))(lauf('Auto-Submitted: auto-replied\r\n' + MAIL)))
gleich('Schleife still weg', (0, 0), (lambda r: (r[0], len(r[1])))(lauf('List-Id: x <team.a.test>\r\n' + MAIL)))
gleich('Fehlermeldung still weg', (0, 0), (lambda r: (r[0], len(r[1])))(lauf(umschlag='')))
gleich('Spam nur an den Ansprechpartner', ['-i -f team-bounces@a.test -- chef@a.test'], [a for a, _ in lauf('X-Spam: Yes\r\n' + MAIL)[1]])
lauf()
gleich('Grenze je Domain: zweite Mail passt, dritte wartet', [(0, 2), (75, 0)], [(lambda r: (r[0], len(r[1])))(lauf(weiter=True)) for _ in range(2)])
boese = MAIL.replace('=?utf-8?q?J=C3=B6rg?=', '=?utf-8?q?A=0ABcc=3A_x=40y.test?=')
gleich('Name schmuggelt keine Kopfzeile ein', None, lauf(boese)[1][0][1]['bcc'])
print('Alles in Ordnung.' if fehler == 0 else '%d fehlgeschlagen' % fehler)
sys.exit(1 if fehler else 0)
