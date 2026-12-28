"""Für tests/real.sh: als post@a.test zwei Sieve-Skripte speichern. Das zweite will ein Programm starten und muss scheitern."""
import base64
import socket
import sys

s = socket.create_connection(('127.0.0.1', 4190), 10)
f = s.makefile('rwb')


def antwort():
    while True:
        zeile = f.readline().decode()
        if not zeile or zeile.startswith(('OK', 'NO', 'BYE')):
            print(zeile.strip())
            return


def sag(text):
    f.write(text.encode())
    f.flush()
    antwort()


antwort()
sag('AUTHENTICATE "PLAIN" "%s"\r\n' % base64.b64encode(('\0post@a.test\0' + sys.argv[1]).encode()).decode())
regel = 'require ["fileinto","mailbox"];\r\nif header :contains "subject" "Rechnung" { fileinto :create "Belege"; }\r\n'
sag('PUTSCRIPT "roundcube" {%d+}\r\n%s\r\n' % (len(regel), regel))
sag('SETACTIVE "roundcube"\r\n')
boese = 'require ["vnd.dovecot.pipe"];\r\npipe "sernuvio-learn-spam.sh";\r\n'
sag('PUTSCRIPT "boese" {%d+}\r\n%s\r\n' % (len(boese), boese))
