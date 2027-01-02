# shellcheck shell=bash
# Shared by the release builder and by the self-extracting package.
release_path() {
    [[ "$1" =~ ^[a-zA-Z0-9._/@-]+$ ]] || return 1
    case "/$1/" in */../*|*/./*|*//*|*/.git/*|*/.env*/*|*/*.local.php/*) return 1 ;; esac
    # Die öffentliche Demo entsteht nur aus dem Quellarchiv; auf einem Panel hat ihr Bauwerk nichts zu suchen
    case "$1" in bin/demo.php|resources/demo/*) return 1 ;; esac
    case "$1" in
        AGENTS.md|README.md|LICENSE|NOTICE|docs/*.md|composer.json|composer.lock|install.sh|rollout.sh|config/routes.php|public/index.php|public/.htaccess|public/assets/app.css|public/assets/app.js|public/assets/composer.js|public/assets/package-jobs.js|public/assets/nodejs.js|public/assets/terminal.js|public/assets/setup.js|public/assets/game-console.js|public/assets/eggs.js|public/assets/vms.js|public/assets/vendor/*.css|public/assets/vendor/*.js|public/assets/vendor/*.txt|bin/*.php|database/migrations/*.sql|lang/*.php|resources/*.php|src/*.php|templates/*.php|vendor/autoload.php|vendor/composer/*.php|vendor/composer/LICENSE|resources/themes/*.json|resources/plugins/*.php|resources/plugins/*.json|resources/plugins/*.sql|resources/plugins/*.css|resources/plugins/*.js)
            return 0 ;;
        deploy/*.sh|deploy/*.php|deploy/*.conf.example|deploy/*.ini.example|deploy/*.example.json|deploy/*.json.example|deploy/*.md|deploy/*.service|deploy/*.timer|deploy/*.socket|deploy/roundcube-skin.css|deploy/roundcube-logo.svg|deploy/sernuvio.logrotate|deploy/sernuvio.sudoers|deploy/sshd-site-isolation.conf|deploy/sernuvio-apply|deploy/sernuvio-cert|deploy/sernuvio-cert-hook|deploy/sernuvio-discover|deploy/sernuvio-php|deploy/sernuvio-site-isolation|deploy/sernuvio-composer|deploy/sernuvio-python|deploy/sernuvio-node|deploy/sernuvio-firewall|deploy/sernuvio-mail|deploy/sernuvio_radicale.py|deploy/sernuvio-mail-fetch|deploy/sernuvio-mail-list|deploy/sernuvio-fpm-pool|deploy/sernuvio-sitetool|deploy/sernuvio-phpapp|deploy/sernuvio-docker|deploy/sernuvio-terminal|deploy/sernuvio-sync|deploy/sernuvio-cluster|deploy/sernuvio-update|deploy/sernuvio-panel-cert|deploy/sernuvio-ssh|deploy/sernuvio-protect|deploy/sernuvio-vpn|deploy/sernuvio-vm|deploy/sernuvio-steam|deploy/sernuvio-serverbackup|deploy/sernuvio-ftp|deploy/sernuvio-usage|deploy/sernuvio-mail-policy|deploy/sernuvio-mail-guard|deploy/sernuvio-sendmail|deploy/sernuvio-mail-tls|deploy/sernuvio-analytics-update|deploy/matomo-plugin/SernuvioLogin/plugin.json)
            return 0 ;;
    esac
    return 1
}

# Dateien früherer Versionen: Was heute nicht mehr mitkommt, stand vielleicht im letzten Update und muss dann weg dürfen. Hier zählt
# deshalb nur ein sicherer Pfad in einem Programmordner, nicht die heutige Liste. Sonst lehnt jedes Update ab, das eine Datei weglässt
# (0.39.0 auf jedem Panel, das 0.38 als Update bekommen hatte).
release_path_before() {
    release_path "$1" && return 0
    [[ "$1" =~ ^[a-zA-Z0-9._/@-]+$ ]] || return 1
    case "/$1/" in */../*|*/./*|*//*|*/.git/*|*/.env*/*|*/*.local.php/*) return 1 ;; esac
    case "$1" in bin/?*|database/migrations/?*|deploy/?*|docs/?*|lang/?*|public/?*|resources/?*|src/?*|templates/?*|vendor/?*) return 0 ;; esac
    return 1
}
