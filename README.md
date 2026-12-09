# caredesk – Shopware 6

Meldet Shopware-, PHP- und Paketversionen an caredesk.

Das Plugin liest nur Versionen aus und sendet sie an caredesk. Es installiert, aktualisiert oder ändert nichts im System.

## Installation per Composer

```bash
composer config repositories.caredesk-shopware6 vcs https://github.com/netzkollektiv/caredesk-shopware6
composer require caredesk/shopware6-report
```

Danach:

```bash
bin/console plugin:refresh
bin/console plugin:install --activate Caredesk
```

Endpunkt und Token in der Plugin-Konfiguration eintragen.

Endpunkt und Projekt-Token stehen in caredesk unter dem jeweiligen Projekt.

## Installation per ZIP

Die aktuelle ZIP-Datei gibt es in caredesk unter „Plugins“.
