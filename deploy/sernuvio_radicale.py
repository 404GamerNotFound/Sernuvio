"""Sernuvio: Anmeldung am Kalender-Dienst (Radicale) mit Adresse und Kennwort des Postfachs.

Gefragt wird Dovecot auf demselben Server. So gelten ein neues Kennwort und eine Sperre des Kontos auch hier, und dieser
Dienst braucht keinen Zugriff auf Kennwörter. Geräte melden sich bei jeder Anfrage neu an, deshalb gilt eine geglückte
Anmeldung fünf Minuten. Beim ersten Mal entstehen ein Kalender und ein Adressbuch: Viele Programme können keine anlegen.
"""
import hashlib
import hmac
import imaplib
import json
import os
import re
import secrets
import shutil
import threading
import time

from radicale.auth import BaseAuth

GOOD_FOR = 300
MAX_FAILURES, WINDOW = 10, 900
ADDRESS = re.compile(r'[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?@[a-z0-9](?:[a-z0-9.-]{0,250}[a-z0-9])')


class Auth(BaseAuth):
    def __init__(self, configuration):
        super().__init__(configuration)
        self._sv_key = secrets.token_bytes(32)
        self._sv_good = {}
        self._sv_failed = {}
        self._sv_lock = threading.Lock()
        self._sv_folder = configuration.get('storage', 'filesystem_folder')

    def _login(self, login, password):
        login = login.strip().lower()
        if ADDRESS.fullmatch(login) is None or not 0 < len(password) <= 1024:
            return ''
        digest = hmac.new(self._sv_key, (login + '\0' + password).encode(), hashlib.sha256).digest()
        now = time.monotonic()
        with self._sv_lock:
            good, since = self._sv_good.get(login, (b'', 0))
            known = hmac.compare_digest(good, digest)
            if known and now - since < GOOD_FOR:
                return login
            failed = [t for t in self._sv_failed.get(login, []) if now - t < WINDOW]
            # Wer das zuletzt richtige Kennwort hat, kommt auch dann hinein, wenn jemand anderes gerade rät
            if len(failed) >= MAX_FAILURES and not known:
                return ''
        accepted = self._sv_ask(login, password)
        with self._sv_lock:
            if accepted is None:
                return ''
            if not accepted:
                if len(self._sv_failed) > 10000:
                    self._sv_failed.clear()
                self._sv_failed[login] = failed + [now]
                if known:
                    del self._sv_good[login]
                return ''
            self._sv_good[login] = (digest, now)
            self._sv_failed.pop(login, None)
        self._sv_first(login)
        return login

    # Bis Radicale 3.2 heißt die Methode login, danach ruft login selbst _login auf
    if not hasattr(BaseAuth, '_login'):
        login = _login

    @staticmethod
    def _sv_ask(login, password):
        """True angenommen, False abgelehnt, None Dovecot nicht erreichbar."""
        try:
            imap = imaplib.IMAP4('127.0.0.1', 143, timeout=15)
        except (OSError, imaplib.IMAP4.error):
            return None
        try:
            imap.authenticate('PLAIN', lambda _: ('\0' + login + '\0' + password).encode())
            return True
        except imaplib.IMAP4.abort:
            return None
        except imaplib.IMAP4.error:
            return False
        except OSError:
            return None
        finally:
            try:
                imap.logout()
            except (OSError, imaplib.IMAP4.error):
                pass

    def _sv_first(self, login):
        root = os.path.join(self._sv_folder, 'collection-root')
        target = os.path.join(root, login)
        if os.path.exists(target):
            return
        os.makedirs(root, mode=0o700, exist_ok=True)
        # Namen mit Punkt am Anfang sieht Radicale nicht
        draft = os.path.join(root, '.sernuvio-' + secrets.token_hex(8))
        calendar, contacts = (os.environ.get('SERNUVIO_DAV_NAMES') or 'Calendar,Contacts').split(',', 1)
        try:
            for name, props in (('calendar', {'tag': 'VCALENDAR', 'D:displayname': calendar, 'C:supported-calendar-component-set': 'VEVENT,VTODO,VJOURNAL'}),
                                ('contacts', {'tag': 'VADDRESSBOOK', 'D:displayname': contacts})):
                os.makedirs(os.path.join(draft, name), mode=0o700)
                with open(os.path.join(draft, name, '.Radicale.props'), 'w', encoding='utf-8') as f:
                    json.dump(props, f)
            os.rename(draft, target)
        except OSError:
            shutil.rmtree(draft, ignore_errors=True)
