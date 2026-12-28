#!/usr/bin/env python3
"""Prüft deploy/sernuvio-mail-fetch gegen einen kleinen nachgebauten IMAP-Server. Ändert nichts außerhalb eines temporären Ordners."""
import importlib.machinery
import importlib.util
import io
import json
import os
import re
import socketserver
import sys
import tempfile
import threading

sys.dont_write_bytecode = True
pfad = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'deploy', 'sernuvio-mail-fetch')
tmp = tempfile.mkdtemp()
os.environ['SERNUVIO_FETCH_STATES'], os.environ['SERNUVIO_FETCH_ROOT'] = tmp + '/s', tmp + '/v'
os.makedirs(tmp + '/s')
lader = importlib.machinery.SourceFileLoader('fetch', pfad)
f = importlib.util.module_from_spec(importlib.util.spec_from_loader('fetch', lader))
lader.exec_module(f)

ordner = {
    'INBOX': [(1, '\\Seen', b'Subject: eins\r\n\r\nA'), (2, '', b'Subject: zwei\r\n\r\n)\r\n* 9 FETCH (UID 99\r\n'), (3, '\\Deleted', b'weg')],
    'INBOX.Gesendet': [(7, '\\Seen \\Answered', b'Subject: raus\r\n\r\nB')],
    'INBOX.Entw&APw-rfe.Alt/Neu': [(5, '\\Draft', b'Subject: entwurf\r\n\r\nC')],
    'INBOX.Alles': [(1, '', b'doppelt')],
}
flaggen = {'INBOX.Alles': '\\All'}
trennen = {'nach': 0}
gueltig = {'wert': 5}


class Imap(socketserver.StreamRequestHandler):
    def handle(self):
        def s(t):
            self.wfile.write(t if isinstance(t, bytes) else t.encode() + b'\r\n')
        s('* OK bereit')
        wahl = None
        for zeile in self.rfile:
            marke, befehl = zeile.decode().strip().split(' ', 1)
            if befehl.upper().startswith('CAPABILITY'):
                s('* CAPABILITY IMAP4rev1')
            elif befehl.startswith('LOGIN'):
                if 'geheim' not in befehl:
                    s(marke + ' NO falsch')
                    continue
            elif befehl.startswith('LIST'):
                for n in ordner:
                    s('* LIST (%s) "." "%s"' % (flaggen.get(n, '\\HasNoChildren'), n))
            elif befehl.startswith('EXAMINE'):
                wahl = ordner[re.search('"(.*)"', befehl).group(1)]
                s('* %d EXISTS' % len(wahl))
                s('* OK [UIDVALIDITY %d] ok' % gueltig['wert'])
            elif 'RFC822.SIZE' in befehl:
                for i, (u, fl, b) in enumerate(wahl):
                    s('* %d FETCH (UID %d FLAGS (%s) RFC822.SIZE %d)' % (i + 1, u, fl, len(b)))
            elif 'BODY.PEEK' in befehl:
                if trennen['nach'] > 0:
                    trennen['nach'] -= 1
                    return
                uids = {int(x) for x in befehl.split()[2].split(',')}
                for i, (u, fl, b) in enumerate(wahl):
                    if u in uids:
                        s(('* %d FETCH (INTERNALDATE " 3-Feb-2020 10:00:00 +0100" BODY[] {%d}\r\n' % (i + 1, len(b))).encode() + b + (' UID %d FLAGS (%s))\r\n' % (u, fl)).encode())
            s(marke + ' OK fertig')


server = socketserver.ThreadingTCPServer(('127.0.0.1', 0), Imap)
threading.Thread(target=server.serve_forever, daemon=True).start()
# Ohne TLS und mit privater Adresse, nur hier
f.PRIVATE_OK = '/'
f.imaplib.IMAP4.starttls = lambda self, k: None
f.time.sleep = lambda s: None
fehler = 0


def lauf(kennwort='geheim', grenze=0):
    sys.stdin = io.StringIO(json.dumps({'address': 'post@a.test', 'host': '127.0.0.1', 'port': server.server_address[1], 'user': 'alt', 'password': kennwort, 'quota_mb': grenze}))
    f.child()
    return json.load(open(tmp + '/s/post@a.test.json'))


def gleich(was, soll, ist):
    global fehler
    print(('ok      ' if soll == ist else 'FEHLER  ') + was)
    if soll != ist:
        fehler += 1
        print('        erwartet:', soll, '\n        bekommen:', ist)


def liste(name=''):
    p = tmp + '/v/a.test/post/' + name + '/cur'
    return sorted((open(os.path.join(p, d), 'rb').read(), d.split(':2,')[1]) for d in os.listdir(p)) if os.path.isdir(p) else None


z = lauf('nein')
gleich('Falsches Kennwort', ('failed', 'auth'), (z['state'], z['error']))
z = lauf()
gleich('Alle Mails da, Gelöschte und „Alle Nachrichten“ nicht', ('done', 4, 4), (z['state'], z['copied'], z['found']))
gleich('Posteingang samt Merkmalen', sorted([(ordner['INBOX'][0][2], 'S'), (ordner['INBOX'][1][2], '')]), liste())
gleich('Gesendet landet in Sent', [(ordner['INBOX.Gesendet'][0][2], 'RS')], liste('.Sent'))
gleich('Unterordner mit Umlaut', [(ordner['INBOX.Entw&APw-rfe.Alt/Neu'][0][2], 'D')], liste('.Entw&APw-rfe.Alt_Neu'))
eine = tmp + '/v/a.test/post/cur/' + os.listdir(tmp + '/v/a.test/post/cur')[0]
gleich('Datum der Mail bleibt', 1580720400, int(os.path.getmtime(eine)))
ordner['INBOX'].append((8, '', b'Subject: neu\r\n\r\nD'))
trennen['nach'] = 2
z = lauf()
gleich('Zweiter Lauf holt nur Neues, auch nach Abbrüchen', ('done', 1, 3), (z['state'], z['copied'], len(liste())))
ordner['INBOX'].append((9, '', b'x' * 2 * 1024 * 1024))
z = lauf(grenze=1)
gleich('Volles Postfach', ('failed', 'quota', 3), (z['state'], z['error'], len(liste())))
gueltig['wert'] = 6
z = lauf()
gleich('Neu nummeriert: nichts doppelt', ('failed', 'renumbered', 3), (z['state'], z['error'], len(liste())))
gleich('Ordnernamen hin und zurück', 'Entwürfe & Größe 日本', f.utf7_decode(f.utf7_encode('Entwürfe & Größe 日本')))
gleich('Ordner bricht nicht aus', '__.x', f.target(set(), '/', '../x'))
f.PRIVATE_OK = '/gibt-es-nicht'
gleich('Private Adresse abgelehnt', 'private', lauf()['error'])
server.shutdown()
print('Alles in Ordnung.' if fehler == 0 else '%d fehlgeschlagen' % fehler)
sys.exit(1 if fehler else 0)
