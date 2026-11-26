# Sernuvio mit selbst betriebenen VPS

Die Rollen des Panels und der Webseiten sind unabhängig. Ein Server übernimmt das Panel und den
Planer. Eine Webseite kann auf einem beliebigen Server ausgeliefert werden. Bei mehreren Zielen
verteilt HAProxy die Anfragen auf die gesunden Ursprünge.

## Replizierte Daten

* **Panel.** Verwende auf allen VPS denselben Projektpfad und dieselbe Sernuvio-Version, denselben
  Anwendungsschlüssel und dieselbe numerische Benutzer- und Gruppen-ID für PHP. Ein DRBD-9-Volume
  mit synchroner Replikation (Protokoll C) enthält das bisherige `storage/`, einschließlich SQLite,
  Panel-Sitzungen und Aufträgen. Lege das Dateisystem einmal auf dem replizierten Gerät an und
  migriere das bisherige `storage/` bei gestopptem Panel und gestoppten Hintergrundaufträgen.
* **Master-Wahl.** Konfiguriere einen Corosync-/Pacemaker-Cluster mit mindestens drei Knoten und funktionierendem
  Fencing für den VPS-Anbieter. Pacemaker fördert höchstens eine Instanz der DRBD-Ressource zum
  Primary und mountet die Filesystem-Ressource nur auf diesem Knoten unter dem Projektpfad als
  `storage/`. Die Mount-Ressource wird nach der Promotion gestartet und vor der Demotion gestoppt.
  Verwende Mehrheitsquorum für DRBD und Pacemaker, `auto-promote no`, `allow-two-primaries no` und
  DRBDs `on-no-quorum io-error` für den Verlust der Mehrheit. Lass den ungemounteten Verzeichnisrumpf im
  Besitz von root und für den PHP-Benutzer schreibgeschützt. Das Panel liefert außerhalb des aktiven
  Mounts HTTP 503 und der lokale Planer beendet seinen Takt.
* **Dateien und Uploads.** Stelle auf den Webservern denselben POSIX-Pfad für die Webseiten aus
  CephFS bereit. Er muss für die Webserverbenutzer mit denselben numerischen IDs nutzbar sein.
  Übernimm bei Bestandsseiten die Verzeichnisse und aktualisiere ihre gespeicherten Dokumentenpfade.
  Die Serverauswahl bestimmt die Auslieferung. Auch eine Seite mit einem Zielserver kann Daten und
  Uploads im replizierten Speicher halten. Webseiten mit serverseitigen Sitzungen brauchen einen
  gemeinsamen Sitzungsspeicher pro Webseite, falls sie auf mehreren Ursprüngen laufen.
  Liegen die Dateien bei genau einem Zielserver ausschließlich lokal, sind Dateimanager und
  Dateisicherungen nur dort möglich, wo dieser Pfad verfügbar ist.
* **Webseiten-Datenbanken.** Stelle MariaDB Galera über drei Datenknoten bereit. Gib Panel und
  Webseiten dieselbe hochverfügbare Datenbankadresse, die schreibfähige Galera-Knoten erkennt.
  Sernuvio übernimmt die Adresse wie im Einzelserverbetrieb aus `/etc/sernuvio/mysql.json`. Falls
  Webseiten eine lokale Datenbank verwendet haben, importiere sie vor der Freigabe in Galera und
  stelle die Anwendung auf die gemeinsame Adresse um.

Quellen für die Einrichtung sind der [DRBD-Leitfaden für Pacemaker](https://linbit.com/drbd-user-guide/drbd-guide-9_0-en/),
die [Pacemaker-Anleitung für promotable Ressourcen und Filesysteme](https://clusterlabs.org/pacemaker/doc/2.1/Clusters_from_Scratch/pdf/Clusters_from_Scratch.pdf),
die [CephFS-Dokumentation](https://docs.ceph.com/en/latest/cephfs/index.html) und die
[Galera-Dokumentation](https://galeracluster.com/documentation/html_docs_mariadb-installation/galera-documentation.pdf).

### Panel-Volume als Pacemaker-Ressource

Das Beispiel setzt einen vorhandenen Cluster, getestetes Fencing und die eingerichtete
DRBD-Ressource `sernuvio` voraus. Passe Gerät und Mountpfad an. Mit der Arbeitskopie der
Cluster-Konfiguration werden Promotion und Mount gemeinsam eingespielt.

```bash
pcs cluster cib sernuvio-cib.xml
pcs -f sernuvio-cib.xml property set stonith-enabled=true no-quorum-policy=stop
pcs -f sernuvio-cib.xml resource create sernuvio-data ocf:linbit:drbd \
    drbd_resource=sernuvio op monitor interval=19s role=Promoted monitor interval=27s role=Unpromoted
pcs -f sernuvio-cib.xml resource promotable sernuvio-data \
    promoted-max=1 promoted-node-max=1 clone-max=0 clone-node-max=1 notify=true
pcs -f sernuvio-cib.xml resource create sernuvio-storage ocf:heartbeat:Filesystem \
    device=/dev/drbd100 directory=/opt/sernuvio/storage fstype=ext4
pcs -f sernuvio-cib.xml constraint colocation add sernuvio-storage with Promoted sernuvio-data-clone
pcs -f sernuvio-cib.xml constraint order promote sernuvio-data-clone then start sernuvio-storage
pcs -f sernuvio-cib.xml constraint
```

`clone-max=0` verwendet die Zahl der Cluster-Knoten. `promoted-max=1` erlaubt weiterhin genau
eine aktive DRBD-Instanz. [Pacemaker Explained](https://clusterlabs.org/projects/pacemaker/doc/2.1/Pacemaker_Explained/pdf/Pacemaker_Explained.pdf)

Spiele die geprüfte Konfiguration mit `pcs cluster cib-push sernuvio-cib.xml --config` ein und
prüfe mit `pcs status`, auf welchem Server das Panel-Volume aktiv ist.

## Sernuvio, Ursprünge und HAProxy verbinden

1. Installiere Sernuvio auf allen VPS. Das Panel muss für HAProxy im privaten Netz per HTTP
   erreichbar sein, zum Beispiel mit `--panel-http --panel-port=8443`. Restriktiere die Panel- und
   Ursprungsports in der Firewall auf die Load Balancer. Das öffentliche Panel verwendet HTTPS
   und setzt sichere Sitzungscookies.
2. Öffne im vorhandenen Panel **System → Mehrserver-Assistent**. Trage die Server, das
   gepromotete DRBD-Gerät, den CephFS-Pfad und die Proxy-Daten ein. Lade die fertige `cluster.json`
   herunter und kopiere sie auf alle VPS. Über **Server hinzufügen** lässt sich der Entwurf schon
   bei der Ersteinrichtung auf mehr als drei Server erweitern. Ohne Browser kann `cluster.example.json` als
   Vorlage dienen. Prüfe die Datei auf jedem VPS im Projektverzeichnis.

   ```bash
   php bin/cluster-setup.php --check cluster.json
   ```

   Installiere sie auf dem aktiven Panel und auf den Bereitschaftsservern entsprechend
   der angezeigten lokalen Rolle.

   ```bash
   # Aktiver VPS mit eingehängtem Volume und Panel-Datenbank
   sudo php bin/cluster-setup.php --install cluster.json active
   # Je Bereitschaftsserver mit DRBD-Gerät und vorbereitetem, ungemountetem Mountpunkt
   sudo php bin/cluster-setup.php --install cluster.json standby
   ```

   Der Installationsbefehl legt `/etc/sernuvio/cluster.json` atomar und lesbar für den
   Dienstbenutzer an. Bestehende Konfigurationen werden abgewiesen. Die lokalen Prüfungen
   zeigen den Mountzustand, den CephFS-Pfad und das Vorhandensein des Zertifikatsordners.
   Für das öffentliche TLS liegen die PEM-Dateien mit Zertifikatskette und Schlüssel auf den
   Load Balancern. DNS beziehungsweise eine ausfallsichere öffentliche Adresse muss diese
   Load Balancer erreichen.
3. Führe auf dem aktiven Panel `php bin/migrate.php` als Sernuvio-Dienstbenutzer aus. Öffne je
   Webseite **Einstellungen → Serverzuordnung für die Bereitstellung** und wähle einen oder
   mehrere Server. Webseiten ohne Auswahl erscheinen im bisherigen Betrieb außerhalb des Plans.
4. Exportiere auf dem aktiven Panel den Routing-Plan, die Konfiguration für HAProxy und die
   vHosts je Zielserver. Der Export erzeugt getrennte Dateien. Räume vHost- oder Portkonflikte
   mit bestehenden Listenern vor der Inbetriebnahme aus dem Weg.

   ```bash
   php bin/cluster.php --routes
   php bin/cluster.php --haproxy > sernuvio-haproxy.cfg
   php bin/cluster.php --vhosts=vps-a > sernuvio-vps-a.conf
   php bin/cluster.php --vhosts=vps-b > sernuvio-vps-b.conf
   php bin/cluster.php --vhosts=vps-c > sernuvio-vps-c.conf
   ```

5. Binde auf jedem Zielserver dessen Datei in nginx ein oder mit `Include` unter Apache. Apache
   braucht zusätzlich `Listen 8080` für den gewählten Webport. Benutze auf allen Exportzielen
   denselben Webserver, dieselben PHP-Socketpfade und denselben Dateipfad für die Webseiten. Für
   vHosts, die außerhalb von Sernuvio gepflegt werden, muss der private Origin selbst den im
   HAProxy-Export angegebenen Gesundheitscheck mit HTTP 204 bereitstellen. Lade die Konfigurationen
   nach `nginx -t` beziehungsweise `apachectl configtest` und `haproxy -c -f sernuvio-haproxy.cfg`.
   Übernimm bei Änderungen zuerst die betroffenen Origins und dann den Load Balancer. Entferne alte
   Origin-Konfigurationen, wenn eine Zuordnung aufgehoben wurde.

Der HAProxy-Export beendet öffentliches TLS und übergibt `X-Forwarded-Proto` an die privaten
Origins. Die HAProxy-Zertifikate werden auf der öffentlichen Seite bereitgestellt und erneuert.
Die vHost-Exporte legen keine Webroot-Dateien, PHP-Pakete oder Systemkonten auf Zielservern an.
Die Ziel-Webserver schreiben ihre eigenen Zugriffsprotokolle. Sernuvio führt diese Protokolle
derzeit nicht zu einer gemeinsamen Website-Statistik zusammen.

## Einen weiteren VPS aufnehmen

1. Installiere dieselbe Sernuvio-Version auf dem neuen VPS. Stelle den gemeinsamen Webseitenpfad
   und den Zugriff auf Galera bereit. Nimm ihn mit Fencing in Corosync/Pacemaker und als Peer der
   DRBD-Ressource auf. Warte die Synchronisierung ab und prüfe den neuen VPS als Bereitschaftsknoten.
   Prüfe bei bestehenden DRBD-Ressourcen die verfügbaren Peer-Plätze. Falls deine Pacemaker-Ressource
   noch eine feste `clone-max`-Vorgabe hat, passe sie bei der Aufnahme an. [DRBD-Leitfaden](https://linbit.com/drbd-user-guide/drbd-guide-9_0-en/) · [Pacemaker Explained](https://clusterlabs.org/projects/pacemaker/doc/2.1/Pacemaker_Explained/pdf/Pacemaker_Explained.pdf)
2. Öffne auf dem aktiven VPS **System → Mehrserver-Assistent**. Trage den neuen Server ein und lade
   die erweiterte `cluster.json` herunter. Kopiere dieselbe Datei auf den neuen und die bisherigen VPS.
3. Aktualisiere die bisherigen Server jeweils mit ihrer aktuellen Rolle, dann installiere die Datei
   auf dem neuen Bereitschaftsserver. Schließe diesen Durchgang auf allen VPS ab, bevor du den
   nächsten Server hinzufügst.

   ```bash
   # Bisheriger aktiver VPS
   sudo php bin/cluster-setup.php --extend cluster.json active
   # Bisherige Bereitschaftsserver
   sudo php bin/cluster-setup.php --extend cluster.json standby
   # Neuer Bereitschaftsserver
   sudo php bin/cluster-setup.php --install cluster.json standby
   ```

4. Erzeuge und verteile die Konfigurationen für HAProxy und den neuen Webserver. Webseiten können
   anschließend gezielt dem neuen VPS zugewiesen werden. Vorhandene Zuordnungen bleiben erhalten.

`--extend` erlaubt genau einen neuen Server pro Durchgang. Der Befehl vergleicht die übrigen Einstellungen
mit der lokalen Datei und übernimmt die Erweiterung atomar. Ein erneuter Aufruf mit derselben Datei
ist möglich, falls ein Durchgang erst auf einem Teil der Server abgeschlossen wurde.

## Abnahme vor der Inbetriebnahme

* Prüfe, dass genau ein Origin für das Panel auf `/_sernuvio/panel-health` mit HTTP 204 antwortet.
* Teste zuerst den geplanten Wechsel. Das `storage/` muss umziehen. Panel-Datensätze und Sitzung
  müssen nach dem Wechsel verfügbar sein. Nur ein Planer darf laufen.
* Schalte anschließend den aktiven VPS ab. Überprüfe Fencing, Quorum und Promotion. HAProxy muss
  zum neuen aktiven Panel wechseln. Prüfe außerdem eine Webseite mit zwei Origins auf Antworten
  des verbleibenden Origins und auf vorhandene Uploads und Datenbankeinträge.
* Prüfe einen Netzwerkausfall zwischen einem VPS und der Mehrheit. Der isolierte Server darf das
  Panel-Volume nicht weiter als unabhängigen Schreibstand nutzen. Prüfe nach der Rückkehr die
  Resynchronisierung und dass das Panel nur auf einem Origin aktiv ist.

Eine Webseite mit genau einem Zielserver wird beim Ausfall dieses Servers erst wieder ausgeliefert,
wenn das Ziel verfügbar ist oder die Zuordnung bewusst geändert und ausgerollt wurde.
