# Unreleased
- Als Vorbereitung für Erstattungen legt das Update zwei Tabellen an, `ledger_direct_xrpl_refund` und
  `ledger_direct_xahau_refund`. Sie bleiben bei einer Deinstallation erhalten, wie der Zähler der
  Destination Tags: Die Zeile einer Erstattung hält fest, was nirgends auf dem Ledger steht (zu
  welcher Bestellung eine Zahlung gehörte, wer bestätigt hat, wohin das Geld zurückgeht, ob die
  Erstattung verbucht ist), und ohne sie ließe sich eine Zahlung ein zweites Mal vollständig
  erstatten.
- Als Vorbereitung für Erstattungen hat die Admin-API Routen, um eine Erstattung einer Zahlung auf dem
  XRP Ledger oder auf Xahau in der Vorschau zu prüfen, anzulegen, zu lesen und abzubrechen und um die
  Transaktion zu nennen, die sie bezahlt hat (`/api/_action/ledger-direct/refund…`); die Liste der
  eingegangenen Zahlungen einer Bestellung sagt, was von jeder Zahlung noch zurückgehen kann. Eine
  Erstattung ist eine Zahlungsanfrage, die Sie in Ihrer eigenen Wallet signieren: Das Plugin hält
  keinen Schlüssel und sendet nichts.
- Als Vorbereitung für Erstattungen wird eine Erstattung an ihrer Bestellung verbucht, sobald der
  Ledger ihre Zahlung zeigt. Die Bestelltransaktion bekommt eine Kopie im Zusatzfeld
  `ledger_direct_refunds` (Transaktions-Hash, Betrag, Asset, Zweck und Datum), und eine Erstattung des
  Bestellwerts setzt die Transaktion auf „Erstattet“ oder „Teilweise erstattet“, wo Shopware diesen
  Übergang kennt; Shopware verschickt dann seine Statusmail. Die Rückgabe eines Überschusses oder
  eines falschen Tokens ändert keinen Status. Die geplante Aufgabe sucht alle fünf Minuten auch nach
  den Zahlungen offener Erstattungen, noch eine Woche nachdem eine Erstattung bezahlt oder
  zurückgezogen wurde, und meldet im Admin, was ungewöhnlich ist.
- Solange eine Erstattung des Bestellwerts offen oder ausgezahlt ist, setzt eine spätere Zahlung die
  Bestellung nicht mehr von selbst auf „bezahlt“: Die Summe, mit der sie beglichen wäre, zählt das
  zurückgegangene Geld noch mit. Eine Zahlung auf die Bestellung, nachdem die Erstattung angelegt
  wurde, in jedem Asset, wird an der Erstattung vermerkt, solange sie offen ist und noch eine Woche
  nach ihrer Auszahlung, mit einer Benachrichtigung an alle, die Bestellungen lesen dürfen. Die
  Bezahlseite zeigt dann statt der Zahlungsaufforderung einen Hinweis („Für diese Bestellung wird eine
  Erstattung bearbeitet. Bitte nicht erneut zahlen.“), die LedgerDirect-Karte der Bestellung
  „Erstattung läuft“ oder „Erstattung ausgezahlt“. Store-API: `quote` und `refresh` antworten mit 409
  `LEDGER_DIRECT__REFUND_IN_PROGRESS`, solange die Bestellung auf Zahlung wartet, sonst wie bisher mit
  410; `check` antwortet mit Zahlungsstatus-Schema 2, Zustand `refund` (`open` oder `executed`) mit
  dem Eingegangenen, und einem `redirect`, solange die Bestellung wartet.
- Benötigt `hardcastle/ledger-direct-core` 0.14.1.
- Als Vorbereitung für Erstattungen nennt die Karte „Eingegangene Zahlungen“ der Bestellung je
  Zahlung, was zurückging, was angefragt ist und was noch zurückgehen kann, und listet ihre
  Erstattungen. „Zurückzahlen“ (für Benutzer, die Bestellungen bearbeiten dürfen) fragt nach dem
  Betrag, zeigt die Erstattung vor dem Anlegen und fragt ohne Destination Tag, wo nichts auf ein
  geteiltes Konto hinweist (sonst wird abgelehnt), ob der Kunde aus einer eigenen Wallet gezahlt hat;
  keine Antwort ist vorbelegt. Eine Erstattung zeigt ihre Zahlungsanfrage als QR-Code und Link, bis
  sie gezahlt oder zurückgezogen ist, mit dem Konto, von dem zu zahlen ist; nach der Zahlung die
  Transaktion und Abweichungen; dazu alles, was Ihr Konto sonst an dieses Ziel gezahlt hat. Das Öffnen
  einer Bestellung fragt keinen Ledger-Knoten; „Nach der Zahlung sehen“ tut es, zehn Minuten lang.
- Der Zahlungsbeleg wird an einer Bestelltransaktion nur noch unter seinem eigenen Zusatzfeld
  geschrieben. Bisher wurden die übrigen Zusatzfelder der Transaktion mitgeschrieben, so wie sie
  einen Moment vorher geladen worden waren, und eine Änderung dazwischen ging verloren.
- Unter Shopware 6.6 setzen eine Teilzahlung und ihr Rest den Zahlungsstatus der Bestellung; ohne JavaScript prüft die Zahlungsseite, indem sie sich neu lädt (GET), und zeigt die verbleibende Zeit in Minuten und Sekunden.
- Der Teil in der Administration lädt auch unter Shopware 6.6: Neben dem Build für 6.7 liegt einer für 6.6.
- Der QR-Code der Zahlungsseite wird auch auf dem Server gezeichnet und erscheint ohne JavaScript; neue Abhängigkeit `bacon/bacon-qr-code`.
- Als Vorbereitung für Erstattungen zahlt „Zurückzahlen“ auch an eine Adresse zurück, die der Kunde genannt hat, mit zweimal eingegebenem Destination Tag; die Erstattung zeigt, wer das Ziel wann eingetragen hat.
- EURGH, ein Euro-Stablecoin von GateHub, auf dem XRP Ledger und auf Xahau: je Chain eine Zahlungsart und ein Schalter, ab Werk aus. Angeboten, solange das Empfangskonto eine Trustline zum Herausgeber hat; eine Bestellung in anderer Währung wird zum Eurokurs umgerechnet.
- RLUSD, USDC und EURC sind bei einer neuen Installation ab Werk aus; ein Update lässt die Schalter, wie sie sind.
- Nach einem Update über die Konsole konnte die Zahlungsart eines neuen Stablecoins fehlen. Beim Einschalten des Stablecoins wird sie angelegt.
- Die Zahlungsarten XRP, RLUSD und USDC nennen ihre Chain „XRP Ledger“ statt „XRPL“, auch nach einem Update.
- Shop zum Ausprobieren (`dev/try`): EURGH auf beiden Chains, und `LD_TRY_CURRENCY=USD` startet die Storefront in US-Dollar.

# 1.12.1
- Shop zum Ausprobieren (`dev/try`): RLUSD und USDC werden einzeln eingeschaltet. Solange ein
  Herausgeber im Testnet fehlt, wie eine Zeit lang nach einem Testnet-Reset, bietet der Shop den
  anderen Stablecoin an; bisher schaltete ein fehlender Herausgeber beide ab. Das Log des Shops nennt
  das abgeschaltete Asset, und der nächste Start versucht es erneut.
- Das Deaktivieren oder Deinstallieren des Plugins schaltet seine Zahlarten ab. Bisher blieben sie an,
  und bei inaktivem Plugin lief dessen Filter im Checkout nicht mehr: Ein Shop, der sie einem
  Verkaufskanal zugeordnet hatte, bot XRP, RLUSD, USDC und XAH weiter an, ohne dass etwas dahinter
  stand. Die Zahlarten selbst bleiben erhalten, für die Bestellungen, die sie tragen.
- Das Aktivieren des Plugins schaltet seine Zahlarten ein, wie es die README schon immer sagt; bisher
  musste jede unter Einstellungen → Zahlungsarten eingeschaltet werden. Angeboten wird eine Zahlart
  weiterhin nur, wenn ihre Chain eingeschaltet ist, eine Empfangsadresse hat und die Zahlart dem
  Verkaufskanal zugeordnet ist. Das Aktivieren schaltet alle ein, auch eine, die Sie vor dem
  Deaktivieren des Plugins selbst abgeschaltet hatten; ein Update lässt sie, wie Sie sie eingestellt
  haben.
- Benötigt `hardcastle/ledger-direct-core` 0.13.2. Im Testnet des XRP Ledger ist RLUSD der Token des
  Herausgebers, den Ripple seit dem Testnet-Reset vom 25.11.2026 verwendet,
  `rpcFL7MzZvGYFCihoUx9nrhhgAp4nSDdvG`. Ein Empfangskonto im Testnet braucht eine Trustline zu diesem
  Herausgeber; die Prüfung des Empfangskontos nennt die Trustline, wenn sie fehlt. Im Mainnet ändert
  sich nichts.
- Mit dem Core 0.13.0 kommt eine Änderung im Zahlungsabgleich: Eine Antwort des Ledger-Knotens, die
  Erfolg meldet, aber keine Liste von Transaktionen enthält, gilt als fehlgeschlagener Abgleich, der
  protokolliert wird, und nicht mehr als „nichts eingegangen“. Die Erstattungen des Core nutzt das
  Plugin noch nicht.
- Mit dem Core 0.13.2 liest der Zahlungsabgleich den zuletzt gespeicherten Ledger bei jedem
  Durchlauf noch einmal. Ein Abgleich, der zwischen zwei Seiten der Antwort des Ledger-Knotens
  scheiterte, konnte sonst den Rest eines Ledgers überspringen, und eine Zahlung darin blieb
  unbemerkt.

# 1.12.0
- Die Einstellung „WalletConnect-Projekt-ID“ sagt, woher die ID kommt (dashboard.reown.com), und
  verweist auf den neuen README-Abschnitt „Setting up WalletConnect“: Konto, Projekt, Domain-Freigabe
  und eine Prüfung, Schritt für Schritt. Jeder Shop braucht seine eigene Projekt-ID.
- Die Karte „Eingegangene Zahlungen“ in den Bestelldetails hat eine Schaltfläche „Aktualisieren“. Die
  Liste zeigt, was der Shop synchronisiert hat, und sobald eine Transaktion nicht mehr offen ist,
  gleicht nur noch der Scheduled Task ihr Empfangskonto ab: Eine zweite Zahlung auf eine bezahlte
  Bestellung oder eine Zahlung auf einen stornierten Versuch erschien bis zu fünf Minuten später. Die
  Schaltfläche fragt das Ledger nach den Empfangskonten aller LedgerDirect-Transaktionen der
  Bestellung (denen aus ihren Zahlungsdatensätzen, also auch nach einem früheren Empfangskonto),
  gedrosselt wie jeder Abgleich, und zeigt die Liste neu. Eine noch offene Transaktion erhält ihren
  Status aus dem, was gefunden wurde, und die LedgerDirect-Karte darüber lädt neu. Ist ein Knoten
  nicht erreichbar, zeigt die Karte, was gespeichert ist, und weist darauf hin, dass die Liste
  möglicherweise nicht aktuell ist.
  `POST /api/_action/ledger-direct/order/{orderId}/payments/refresh` liefert die Liste sowie `sync`
  (`synced`, `throttled`, `failed`) jedem, der die Bestellung lesen darf
- Die Zahlungsseite nutzt @ledger-direct/payment-ui 0.6.0 statt 0.5.0.
  - **WalletConnect funktioniert und hat einen eigenen Button.** Mit einer WalletConnect-Projekt-ID
    steht „Mit Wallet-App bezahlen (WalletConnect)“ über „Mit Browser-Wallet bezahlen“, auf jeder
    Bildschirmbreite, und öffnet den Dialog von WalletConnect mit dem Code zum Scannen. Bisher zeigte
    der Klick nichts zum Scannen. Die Wallet-App erfährt Name und Favicon des Shops statt des
    Hostnamens. Der Button „In Wallet-App öffnen“ auf dem Handy gehört jetzt allein Xaman; bisher
    öffnete er WalletConnect, wenn kein Xaman-Schlüssel gesetzt war.
  - **Adresse und Destination Tag als eigene QR-Codes,** in einem Dialog neben ihren Kopier-Buttons,
    für Wallets, deren Scanner ein Feld nach dem anderen füllt (Joey Wallet liest keine
    Zahlungsanfrage).
  - Die Überschrift über dem QR-Code nennt auf dem XRP Ledger und auf Xahau Xaman („Mit Xaman
    scannen“), die Bildunterschrift auf dem XRP Ledger ebenso; Stellar behält „Mit Wallet-App
    scannen“. Die Bildunterschrift steht zentriert unter dem Code, das „oder“ zwischen den
    Alternativen ist größer, die Wallet-Meldung zentriert.
  - Im Build ändern sich nur ledger-direct.js und die Kopie des Stylesheets; die übrigen Chunks sind
    byte-identisch.
- Die Zahlungsseite nutzt @ledger-direct/payment-ui 0.5.0 statt 0.4.2. Die Browser-Erweiterung
  von Joey Wallet steht in der Wallet-Liste, wenn sie installiert ist; sie verbindet sich auf dem
  Netz der Seite, zahlt auf keinem anderen, und eine Verbindung, die Joey beendet (Zugriff
  entzogen, Konto entfernt, Netz gewechselt), wird vergessen, sodass der nächste Klick Joey neu
  fragt. Ein Wallet-Fehler (anderes Netz, Wallet antwortet nicht, Zahlung fehlgeschlagen) erscheint
  jetzt als Warnkasten statt als graue Zeile unter dem Hinweis, wo er übersehen wurde. Nur
  ledger-direct.js und die Kopie des Stylesheets ändern sich; der Wallet-Chunk und die übrigen
  Chunks sind byte-identisch.
- Wechselt ein Kunde nach der Bestellung die Zahlungsart (im Konto über „Zahlungsart ändern“ oder mit
  dem zweiten Versuch nach einer fehlgeschlagenen Zahlung), zeigt die Zahlungsseite die neue Zahlung.
  Bisher sahen Seite und Statusabfrage auf die erste Transaktion der Bestellung, die Shopware beim
  Wechsel storniert: Wer von XRP zu RLUSD oder von Vorkasse zu XRP wechselte, landete sofort wieder im
  Shop und erreichte die Zahlungsseite des neuen Versuchs nicht. Ein Browser-Tab, der noch die Zahlung
  vor dem Wechsel zeigt, geht bei seiner nächsten Statusabfrage zur neuen über, damit niemand an
  Adresse und Tag eines stornierten Versuchs zahlt; nach dem Wechsel zu einer Zahlungsart, die nicht
  von LedgerDirect ist, führt er zur Bestellung. Die Adresse der Seite und ihre Statusabfrage nennen
  die Transaktion, für die sie gelten (`orderTransactionId`); die Store-API-Routen `check`, `quote`
  und `refresh` folgen ebenfalls der aktuellen Transaktion und nehmen denselben Parameter an. Der
  Wechsel zu einer LedgerDirect-Zahlungsart setzt voraus, dass für sie „Zahlartwechsel nach
  Bestellabschluss erlauben“ eingeschaltet ist, was das Plugin ausgeschaltet lässt; der Wechsel von
  LedgerDirect zu einer Zahlungsart von Shopware ist in jedem Shop möglich
- Die Bestelldetails listen die eingegangenen Ledger-Zahlungen einer Bestellung: eine Karte
  „Eingegangene Zahlungen“ unter der LedgerDirect-Karte (Tab Details), mit einer Zeile je Zahlung für
  jede LedgerDirect-Transaktion der Bestellung: Eingang, Absender, Betrag und die Transaktion als Link
  zum Explorer. Stornierte und fehlgeschlagene Transaktionen stehen ebenfalls dort, auch wenn die
  aktuelle Transaktion der Bestellung zu einer anderen Zahlungsart gehört; so findet sich eine
  Zahlung, die verspätet eingegangen ist. Eine Zahlung in einem anderen als dem geforderten Asset wird
  aufgeführt und als nicht angerechnet markiert; Zahlungen in einem anderen Netzwerk (Testnet und
  Mainnet teilen sich Konto und Tag) fehlen. Gelesen wird, was der Shop synchronisiert hat;
  `GET /api/_action/ledger-direct/order/{orderId}/payments` liefert die Liste jedem, der die
  Bestellung lesen darf
- Die LedgerDirect-Karte in den Bestelldetails zeigt ihre Zeilen auch, solange nichts eingegangen
  ist. Bei einer Bestellung, die auf ihre Zahlung wartet oder deren Kursgültigkeit abgelaufen ist,
  endete die Karte nach dem Status: Die Zeile „Kurs gültig bis“ rief einen Datumsfilter auf, den die
  Komponente nicht hatte
- Die LedgerDirect-Karte in den Bestelldetails übergeht eine Antwort, die verspätet für eine andere
  Transaktion eintrifft. Wechselten die Bestelldetails zu einer anderen Transaktion, während die Karte
  noch lud, konnte die frühere Antwort zuletzt ankommen und die Zahlung jener Transaktion unter der
  aktuellen zeigen
- Ein Zahlungsdatensatz mit einem Feld vom falschen Typ (etwa einem leeren oder textförmigen
  Destination Tag) gilt als unlesbar, wie einer, dem ein Feld fehlt: Die LedgerDirect-Karte meldet,
  dass sie den Datensatz nicht lesen kann, und „Eingegangene Zahlungen“ nennt ihn und listet die
  übrigen Transaktionen. Bisher schlug der Typfehler des Cores durch: Die Karte meldete, sie könne
  nicht laden, und die Liste schlug als Ganzes fehl. Der Checkout bricht bei einem solchen Datensatz
  weiter ab, statt einen neuen Kurs darüberzuschreiben: Konto und Tag können intakt und schon bezahlt
  sein
- Für Shops mit externem Frontend: `quote` und `refresh` der Store API nennen die Transaktion, für die
  sie antworten, als `orderTransactionId`. Ein Frontend, das sie bei `check` mitschickt, erfährt, wenn
  der Kunde inzwischen die Zahlungsart gewechselt hat: Der Status trägt dann ein `redirect` zur
  Zahlungsseite, auf der ein neues `quote` die neue Zahlung ist. Ohne die Angabe zeigte eine offen
  gelassene Zahlungsseite weiter Adresse, Tag und Betrag der stornierten Zahlung, während ihr Status der
  der neuen war. Die Zahlungsseite der Storefront macht das bereits so. Das Feld ist neu, sonst ändert
  sich an den Antworten nichts

# 1.11.1
- Die Zahlungsseite nutzt @ledger-direct/payment-ui 0.4.2 statt 0.4.0, das Teilzahlungen im
  Wallet-Ablauf behebt: Nach einer Teilzahlung öffnet ein Wallet-Knopf die Zahlung des Rests, statt
  die Seite immer wieder neu zu laden; eine XRP-Zahlung, deren Betrag sich ändert, während die Wallet
  verbindet, lädt neu, statt den alten Betrag zu signieren; eine Seite, die inzwischen bezahlt oder
  abgelaufen ist, signiert nichts; und eine ältere Statusantwort, die spät eintrifft, setzt die Seite
  nicht mehr zurück. Nach der Zahlung führt die Seite genau einmal zur Bestellbestätigung: Ein Klick auf
  den Knopf, während der Countdown ablief, führte auf eine Fehlerseite (die Bestellung war bezahlt). Das
  Storefront-Bundle ist neu gebaut, sein Stylesheet unverändert

# 1.11.0
- Benötigt `hardcastle/ledger-direct-core` 0.12.0. Die Kasse bietet nur an, was das Empfangskonto
  annehmen kann. Ein Token, den das Konto nicht empfangen kann (keine Trustline, eingefroren, voll,
  nicht autorisiert), fehlt in der Auswahl, damit keine Bestellung entsteht, die niemand bezahlen kann.
  Ein noch nicht aktiviertes Konto im XRP Ledger oder in Xahau behält das native Asset, dessen erste
  Zahlung es aktiviert. Ist der Knoten nicht erreichbar, fehlen die Token und das native Asset bleibt
- Stellar: Einem Konto, das es nicht gibt, wird nichts angeboten, auch kein XLM. Eine Stellar-Zahlung
  legt ihr Ziel nie an
- Die Konfigurationskarte jeder Chain zeigt, was dem gespeicherten Empfangskonto fehlt, neben den
  Optionen, die schaltbar bleiben
- Jeder Text für Kunden und Händler in sechs Sprachen: Englisch, Deutsch, Französisch, Niederländisch,
  Spanisch und europäisches Portugiesisch. Französisch, Niederländisch, Spanisch und Portugiesisch sind
  neu, für Storefront, Administration, Konfiguration und die Namen der Zahlungsarten. Die Begriffe folgen
  dem LedgerDirect-Glossar („Herausgeber“ für Issuer, „Kasse“ für Checkout, „Kurs“, „Kursgültigkeit“)
- Die Meldung für eine Bestellung, die sich nicht mit LedgerDirect bezahlen lässt, ist übersetzt; sie
  war englisch
- Die Kasse zeigt die Icons der LedgerDirect-Zahlungsarten. Das Template lag unter einem Pfad, den die
  Storefront nie einbindet, deshalb zeigten 6.6 und 6.7 keine

# 1.10.2
- Benötigt `hardcastle/ledger-direct-core` 0.11.3. Die Zahlungsanfrage im QR-Code und hinter dem
  Xaman-Knopf nennt ihr Netz jetzt auch im XRP Ledger, wie bisher schon in Xahau. Bisher zahlte
  Xaman in dem Netz, das in der Wallet gerade offen war: Eine mit einem Xahau-Konto gescannte
  XRP-Zahlung öffnete eine XAH-Zahlung über denselben Betrag
- Die Zahlungsseite nutzt @ledger-direct/payment-ui 0.4.0 statt 0.3.0: Die Wallet-Bibliothek ist
  xrpl-connect 1.0.0 mit xrpl 5 statt des Release-Kandidaten 1.0.0-rc.2. Unter anderem übermittelt die
  Xaman-Wallet die Zahlung jetzt selbst an den Ledger, und die Prüfung, welche Wallets verfügbar sind,
  bricht nach einer Wartezeit ab, statt hängen zu bleiben. Das Storefront-Bundle ist neu gebaut, sein
  Stylesheet unverändert

# 1.10.1
- Benötigt `hardcastle/ledger-direct-core` 0.11.1. Sind sich die Kursquellen uneinig, bekommt das Plugin
  keinen Kurs statt eines veralteten
- Ein Testnet-Reset, wie der für das Testnet des XRP Ledger am 25.11.2026 angekündigte, kostet je
  Empfangskonto im XRP Ledger und in Xahau eine fehlschlagende Anfrage: Der Abgleich merkt sich den
  Reset im Cache des Shops. Bisher begann jeder Abgleich eines Kontos mit Zahlungen von vor dem Reset
  mit einer fehlschlagenden Anfrage, einer Warnung im Log und einem vollständigen Abruf der
  Kontohistorie
- Ist für einen neuen Betrag kein Kurs zu bekommen, kann es der Kunde erneut versuchen, statt auf
  einer Fehlerseite zu landen. „Neuen Betrag anfordern“ auf einer abgelaufenen Zahlungsseite lässt
  die Seite samt Schaltfläche, wie sie war, und sagt, dass der Kurs vorübergehend nicht verfügbar
  ist. `payment/refresh` der Store API antwortet mit `409 LEDGER_DIRECT__PRICE_UNAVAILABLE` statt 500
  und lässt den Betrag der Bestellung unverändert. Im Checkout schlägt die Zahlung wie bisher fehl;
  die Zahlungsseite der Bestellung sagt jetzt, warum, und dass ein neuer Versuch gleich klappen kann.
  `ledger-direct:xrp-price:lookup` gibt eine Fehlerzeile statt eines Stacktraces aus (#64)

# 1.10.0
- Die LedgerDirect-Karte in den Bestelldetails ist auf Shopware 6.7 wieder da. Seit 1.7.0 nannten
  die gebauten Administrationsdateien ein Skript, das im Release nicht enthalten war:
  `.vite/entrypoints.json` und `manifest.json` zeigten noch auf `ledger-direct-rTdLB6k2.js`, nachdem
  der Build es durch `ledger-direct-BK50jI7P.js` ersetzt hatte; die Administration forderte eine Datei
  an, die mit 404 antwortete, und der Anteil des Plugins lud nie. Das Manifest nennt wieder die
  ausgelieferte Datei, und ein Test prüft, dass die Einstiegspunkte ausgelieferte Dateien nennen und
  das gebaute Skript die Texte jeder Chain enthält
- Xahau: XAH im [Xahau](https://xahau.network)-Netzwerk, einer eigenen Chain mit dem Protokoll des XRP
  Ledger, bezahlt per Destination Tag. Eine Konfigurationskarte „LedgerDirect - Xahau“ direkt unter der
  des XRP Ledger, standardmäßig aus; die Zahlart wird mit dem Plugin angelegt. Der QR-Code nennt das
  Xahau-Netzwerk, sodass Xaman den Wechsel anbietet, falls ein anderes eingestellt ist; die
  Wallet-Schaltflächen bleiben auf einer Xahau-Seite aus. Xahau hat eigene Tabellen
  (`ledger_direct_xahau_tx`, `ledger_direct_xahau_destination_tag`, per Migration angelegt) und teilt
  nichts mit dem XRP Ledger, auch nicht für ein Konto, das es auf beiden gibt. Benötigt
  `hardcastle/ledger-direct-core` 0.11
- `ledger-direct:xrpl-transaction:sync` und `ledger-direct:xrpl-transaction:lookup` nehmen `--chain XAHAU`
- Eine Vorschau-Chain läuft nur in ihrem Testnet: Den Testnet-Schalter der Stellar-Karte auszuschalten
  wird beim Speichern abgelehnt, wie ein falsches Konto, und eine Installation, deren Stellar-Karte schon
  auf Mainnet steht, bietet dort nichts an; ihre offenen Bestellungen werden weiter dort abgeglichen, wo
  sie bezahlt wurden
- `e2e.yml` lässt den Fallkatalog nach dem XRP Ledger auch auf Xahau laufen, aus einem eigenen CI-Treasury
  (`LEDGERDIRECT_CI_XAHAU_TREASURY_SEED` / `_ADDRESS`)
- Die Zahlarten XLM und EURC der Stellar-Vorschau haben im Checkout ihr Icon; bisher erschien ein
  defektes Bild
- In fünf Minuten ausprobieren: `dev/try` startet einen vollständigen Shopware-6.7-Shop mit dem Plugin im
  XRP-Ledger-Testnet (`docker compose up -d --wait`): eine Startseite auf Englisch und Deutsch, die die Demo
  erklärt und drei handbemalte Miniaturen anbietet, ein Demo-Artikel für 1 EUR in einer eigenen Kategorie,
  eine eigene Testnet-Wallet des Shops mit Trustlines für RLUSD und USDC und ein Demo-Admin-Zugang. Ein
  CI-Job baut ihn bei jedem Pull Request, installiert das Plugin wie ein Händler in ein frisches Shopware,
  prüft Zahlungsseite und Status-Endpunkt und geht die Storefront in einem echten Browser durch, von der
  Startseite bis zur Zahlungsseite, mit XRP, RLUSD und USDC. Bilder und Texte der Miniaturen stehen nicht
  unter der MIT-Lizenz (`dev/try/catalog/NOTICE.md`); Store-Zip und Composer-Paket lassen `dev` weg
- Die Statusabfrage der Zahlungsseite (`/ledger-direct/payment/check/{orderId}`) lehnt in jeder Umgebung
  mit JSON ab: `403 {"error":"forbidden"}`, wenn weder der Schlüssel noch die Sitzung des Kunden die Bestellung
  freigibt, `404
  {"error":"no_payment_intent"}` für eine Bestellung ohne XRPL-Angebot — dieselben Antworten wie in den
  Plugins für Magento und PrestaShop. In `prod` antwortete Shopware in beiden Fällen mit seiner
  HTML-Fehlerseite. Die Zahlungsseite hat diese Antwort nie gelesen, für Kunden ändert sich also nichts; ein
  Client, der die Ablehnung auswertet, bekommt jetzt JSON. Die Store-API-Route bleibt unverändert

# 1.9.0
- Store-API für Headless-Frontends, zweiter Teil. `check` liefert `hash`, sobald eine Zahlung verbucht ist:
  Die Erfolgsansicht der Zahlungsseite zeigt die Transaktion mit Explorer-Link — dafür gab es seit 1.4.0 eine
  Zeile, die keine Plattform je gefüllt hat — und auch die Bestellseite eines Frontends kann sie zeigen
- `POST /store-api/ledger-direct/payment/refresh/{orderId}`: ein aktuelles Angebot, mit neuer Quotierung für
  eine Bestellung, deren Angebot abgelaufen ist — der Knopf „Angebot abgelaufen“ einer Frontend-Zahlungsseite.
  Eine Bestellung mit verbuchter Zahlung, zu wenig oder im falschen Asset, bekommt ihr aktuelles Angebot
  unverändert zurück; Konto und Tag bleiben gleich, sofern das Empfangskonto nicht zwischenzeitlich geändert wurde
- `quote` gibt ein abgelaufenes Angebot so heraus, wie die Seite es zeigt, mit `page.state` `expired`, statt
  mit 410 zu antworten (1.8.0); 410 bleibt für eine Bestellung, die nicht mehr auf eine Zahlung wartet. Ein
  Frontend baut dieselbe abgelaufene Seite wie die Storefront und erneuert von dort
- Die drei Routen stehen im OpenAPI-Dokument der Store-API (`/store-api/_info/openapi3.json`), mit den Schemata
  von Angebot, Zahlungsseiten-Werten und Zahlungsstatus, sodass sich API-Clients daraus erzeugen lassen

# 1.8.0
- Store-API für Headless-Frontends, erster Teil: `GET /store-api/ledger-direct/payment/quote/{orderId}`
  antwortet einem Gast mit dem `deepLinkCode` der Bestellung, wie `check` es immer getan hat, statt einen
  angemeldeten Kunden zu verlangen. Ein falscher Code und die Bestellung eines anderen Kunden bekommen
  dasselbe 403, eine nie mit LedgerDirect quotierte Bestellung 404, ein abgelaufenes Angebot oder eine Bestellung, die nicht mehr auf eine Zahlung wartet, 410 (bisher 500)
- Die `quote`-Nutzlast bekommt `page` (`schema_version` 1): jeden Wert, aus dem die Zahlungsseite
  aufgebaut wird, für XRP, RLUSD, USDC und die Stellar-Assets gleichermaßen — Zustand, Restlaufzeit, Beträge
  wie die Seite sie zeigt, Konto, Tag bzw. Memo, Herausgeber und Währungscode, die Zahlungsanfrage für den
  QR-Code, Explorer-Basis und die Kennungen der Wallet-Apps. Die Zahlungsseite der Storefront rendert aus
  derselben Wertemenge (`PaymentPageView`), die beiden können also nicht auseinanderlaufen. Die flachen
  Felder von `quote` bleiben, wie sie waren
- Die Route `price` ist entfernt; sie war seit der ersten Version ein Platzhalter mit der Antwort
  `{"todo": "implement"}`. Was sie liefern sollte, liefert `quote`
- Eine Karte „LedgerDirect – Externes Frontend“ in der Konfiguration, je Verkaufskanal, standardmäßig leer:
  die URL der Zahlungsseite des Frontends (`{orderId}`, `{deepLinkCode}`, `{returnUrl}`), die
  `handle-payment` statt der Storefront-Seite liefert, und die URL seiner Bestellseite (`{orderId}`,
  `{deepLinkCode}`), auf der eine Zahlung nach Ablauf des Zahlungs-Tokens landet. Werte werden URL-kodiert
  eingesetzt; eine Vorlage ohne `{deepLinkCode}` oder ohne absolute `https://`-URL (`http://` nur für localhost) wird beim
  Speichern abgelehnt. Für
  einen Verkaufskanal ohne die Einstellungen ändert sich nichts
- README: ein Abschnitt „Headless / externes Frontend“ zur Store-API, zu den Weiterleitungszielen und zur
  `headers`-Option des Zahlungsseiten-Pakets
- Zahlungsseiten-Paket 0.3.0 (die `headers`-Option für den Poll); das Verhalten der Storefront ist unverändert

# 1.7.0
- Stellar als zweite Chain, **als Vorschau** (Core 0.10): Zahlarten XLM, USDC und EURC, bezahlt per
  Memo-ID, über Horizon synchronisiert, nach denselben Regeln abgewickelt wie auf dem XRP Ledger. Eine
  Karte „LedgerDirect – Stellar (Vorschau)" in der Konfiguration, standardmäßig aus; sonst zeigt sich
  nichts von Stellar, bis sie an ist. Das Einschalten legt die Stellar-Zahlarten an, die im Checkout
  erscheinen, sobald ein Empfangskonto hinterlegt ist. Noch nicht für den Produktivbetrieb
- Ein herausgegebenes Stellar-Asset (USDC, EURC) wird im Checkout nur angeboten, solange das Empfangskonto
  eine Trustline zu seinem Herausgeber hat; ohne sie würde die Zahlung in der Wallet des Kunden scheitern
- Die Zahlungsseite sagt auf Stellar „Memo-ID" statt „Destination Tag", der QR-Code trägt eine
  SEP-7-Zahlungsanfrage, die Transaktion verlinkt auf stellar.expert. Die Browser-Wallet-Sektion gibt es
  nur auf dem XRPL (Zahlungsseiten-Paket 0.2.0)
- Die LedgerDirect-Karte in der Bestelldetailansicht zeigt bei einer Stellar-Bestellung Memo-ID und
  stellar.expert-Link
- Konsolenbefehle nehmen `--chain XRPL|STELLAR`; die Preisabfrage nimmt `--asset`
- Zwei neue Tabellen, `ledger_direct_stellar_payment` und `ledger_direct_stellar_memo`, werden beim Update
  angelegt

# 1.6.0
- Die Konfiguration ist auf mehrere Chains ausgelegt. Die Karte „XRP Ledger" bekommt den Schalter
  „Zahlungen über das XRP Ledger annehmen" (an bei jeder Installation mit hinterlegter
  Empfangsadresse); eine zweite Chain bekommt eine eigene Karte gleichen Aufbaus. Nichts wurde
  umbenannt, keine Einstellung muss neu eingetragen werden
- Zahlarten, deren Chain ausgeschaltet ist, deren Empfangsadresse fehlt oder deren Asset deaktiviert
  ist, erscheinen nicht mehr im Checkout. Bisher wurde ein deaktivierter Stablecoin weiter angeboten
  und scheiterte erst, wenn der Kunde ihn wählte
- Eine Empfangsadresse wird beim Speichern geprüft: eine Adresse, die kein Konto auf dieser Chain
  ist, wird mit Hinweis abgelehnt; Leerzeichen oder Zeilenumbrüche um eine eingefügte Adresse werden
  entfernt
- Core 0.10: Zahlarten, ihre Assets und das Adressformat der Chain kommen aus dem `ChainCatalog` des
  Cores; das Plugin führt keine eigene Liste mehr. Intern ein Zahlungs-Handler je Chain statt je Asset;
  die drei XRP-Ledger-Zahlarten behalten IDs, Namen und Handler-Kennungen
- Core 0.10: eine Zahlung auf dem anderen Netz — eine Testnet-Zahlung für eine Mainnet-Bestellung —
  begleicht nie eine Bestellung und erscheint nie als Falsch-Token-Zahlung
- Vorbereitung für Stellar (XLM, USDC, EURC), das mit 1.7.0 folgt

# 1.5.2
- Store-Validierung: Eine Migration liest einen Spaltennamen nicht mehr über eine Doctrine-DBAL-Klasse,
  die Shopware 6.8 als veraltet markiert. Keine Verhaltensänderung

# 1.5.1
- Core 0.9: Die synchronisierten Transaktionen speichern die CTID in der Spalte `tx_ctid` statt
  `ctid`, dem Namen, den ab jetzt alle LedgerDirect-Plugins verwenden (PostgreSQL reserviert `ctid`
  für eine Systemspalte). Eine Migration benennt die Spalte beim Update um; für Kunden und Händler
  ändert sich nichts
- Core 0.9: Eine Transaktion mit fehlerhafter CTID wird beim Synchronisieren übersprungen und
  protokolliert, statt gekürzt gespeichert zu werden

# 1.5.0
- Eine LedgerDirect-Karte im Bestelldetail (Tab Details, unter der Transaktionskarte): Zustand der
  Zahlung, was quotiert wurde (Asset, Betrag, Kurs, Empfangskonto, Destination Tag, Herausgeber,
  Kursgültigkeit), was eingegangen ist — bei falschem Token mit dessen Namen und Herausgeber —, was
  noch offen ist, und die Transaktion als Link zum XRPL-Explorer. Nur lesend; der Server berechnet
  alles über die neue Admin-Route `/api/_action/ledger-direct/payment-info/{orderTransactionId}`
  (`order:read`)
- Der Scheduled Task synchronisiert das konfigurierte Empfangskonto bei jedem Lauf, sodass auch eine
  Zahlung auf eine bereits stornierte Bestellung erfasst wird

# 1.4.4
- Core 0.8.1: Eine Zahlung in der anderen Asset-Klasse — ein Token für eine XRP-Bestellung oder XRP für
  eine Token-Bestellung — wird als Zahlung im falschen Token mit dem vollen Restbetrag gemeldet
  (Transaktion `paid_partially`), statt ignoriert zu werden. Bisher blieb die Seite auf „Warten", während
  das Geld auf dem Ledger lag

# 1.4.3
- Core 0.8: Die Zahlungsanfrage hinter dem QR-Code (`PaymentUri`) und die Regel für die Akzentfarbe
  (`AccentColor`) kommen jetzt aus der geteilten Core-Bibliothek; die Kopien im Plugin sind weg. Für
  Kunden und Händler ändert sich nichts

# 1.4.2
- Verhalten und Design der Zahlungsseite kommen jetzt aus dem geteilten Paket `@ledger-direct/payment-ui`
  (0.1.1), demselben Code, den jedes LedgerDirect-Plugin rendert; die lokale Kopie ist weg. Die Wurzel der
  Seite trägt den geforderten Betrag als `data-ld-amount-requested`; die alten IDs `xrp-amount`,
  `token-amount`, `destination-account` und `destination-tag` entfallen. Für Kunden ändert sich nichts

# 1.4.1
- Aufräumen nach 1.4.0: tote Dateien entfernt (Cypress-Reste, eine unbenutzte Exception-Klasse),
  Lint-Warnungen in den Skripten der Zahlungsseite bereinigt, das Store-Zip liefert das committete
  Storefront-Bundle unverändert aus, statt es ein zweites Mal zu bauen. Keine Verhaltensänderung

# 1.4.0
- Die Zahlungsseite ist neu gestaltet: Der zu sendende Betrag ist das Größte auf der Seite und
  hat einen Kopier-Button, der Fiat-Betrag steht darunter; Empfängeradresse, Destination Tag (als
  Pflicht markiert, mit dem Hinweis direkt darunter) und bei Tokens der Herausgeber sind
  nummerierte Felder mit Kopier-Buttons; Countdown in Minuten und Sekunden mit Balken; eine Spalte
  auf dem Handy; Dunkelmodus folgt dem System; keine Webschrift wird geladen
- Ein QR-Code mit Empfängeradresse, Destination Tag und Betrag (bei Tokens auch Währung und
  Herausgeber) — das Abtippen des Tags war die größte Fehlerquelle. Mit Xaman am Testnet
  verifiziert: Adresse, Tag und Betrag werden wie angezeigt übernommen
- Browser-Wallets über XRPL Connect: Crossmark, GemWallet, MetaMask Snap, Ledger, Otsu und Xyra
  werden angeboten, wenn sie erkannt werden; Xaman und WalletConnect, wenn der Händler ihre
  öffentliche Kennung in der neuen Konfigurationskarte „Zahlungsseite" einträgt. Die
  Wallet-Bibliothek wird erst beim Öffnen der Wallet-Liste geladen
- Neue Konfigurationskarte „Zahlungsseite": Shop-Logo, ein Bild aus der Medienverwaltung oder
  ein Monogramm; eine Akzentfarbe (eine zu helle Farbe für weiße Schrift fällt auf den Standard
  zurück)
- Eine Teilzahlung macht den Restbetrag zum Hauptbetrag mit Fortschrittsbalken; ein abgelaufener
  Betrag ist durchgestrichen und nicht kopierbar; eine eingegangene Zahlung zeigt eine
  Bestätigung vor der Weiterleitung
- Behoben: Der Herausgeber wurde nie angezeigt, obwohl der Hinweis zum falschen Token darauf
  verwies; der Destination-Tag-Hinweis sagte bei jedem Asset „XRP"; der Kurs stand verkehrt herum
- Der Prüfen-Button funktioniert ohne JavaScript
- Die Zahlungsart-Icons im Checkout existieren jetzt; der verirrte Link „Zahlungsart ändern" ist
  weg
- Verhalten und Design der Seite sind frameworkfrei (payment-ui/) und werden mit den anderen
  LedgerDirect-Plugins geteilt

# 1.3.0
- Gastbestellungen können bezahlt werden: Zahlungsseite und Zahlungsstatus-Endpunkt verlangen
  keinen Login mehr. Der Link-Code der Bestellung — derselbe wie hinter dem Gast-Bestelllink in der
  Bestätigungsmail — öffnet sie, sodass ein Gast nach der Bestellung die Zahlungsanweisung sieht
  statt einer Login-Seite, und derselbe Link eine Stunde später in einem neuen Browser noch geht
- Die Zahlungsseite zeigt einen von fünf Zuständen — wartend mit Countdown, abgelaufen mit
  Schaltfläche für einen aktualisierten Betrag, teilweise bezahlt, im falschen Token bezahlt,
  bezahlt — und fragt den Status alle acht Sekunden ab; sie lädt nicht mehr neu und verlässt sich
  erst, wenn die Bestellung bezahlt oder geschlossen wurde
- Zwei Teilzahlungen addieren sich: Wer den Restbetrag nachsendet, begleicht die Bestellung
- Der Händler sieht eine Teilzahlung oder eine Zahlung im falschen Token sofort als „Teilweise
  bezahlt" in der Administration und „Bezahlt", sobald die Bestellung beglichen ist — dafür muss
  der Kunde nicht mehr in den Shop zurückkehren, und ein zwischenzeitlich abgelaufenes
  Zahlungs-Token lässt eine bezahlte Bestellung nicht mehr offen
- Der Abgleich mit dem Ledger läuft höchstens alle fünf Sekunden je Empfangskonto, egal wie viele
  Kunden auf ihrer Zahlungsseite warten
- Der Status-Endpunkt antwortet mit derselben Nutzlast wie alle anderen LedgerDirect-Plugins
  (`schema_version`, `state`, `base_asset`, `amount_requested`, `amount_paid`, `shortfall`,
  `seconds_left`) plus `redirect`, sobald die Bestellung nicht mehr wartet
- Benötigt hardcastle/ledger-direct-core 0.7

# 1.2.0
- Destination-Tags starten je Empfangskonto an einer zufälligen Stelle statt immer bei null; zwei
  Shops auf derselben Wallet vergeben damit nicht länger dieselben Tags — bisher konnte so die
  Zahlung des einen Shops die Bestellung des anderen bezahlen
- Welche Transaktion auf einem Destination-Tag eine Bestellung bezahlt, entscheidet jetzt die
  Asset-Klasse statt der Zeilenreihenfolge: eine Fremdzahlung im anderen Asset blockiert nicht mehr
  die echte
- Der Sync-Cursor wird je Empfangskonto und Netzwerk geführt und erholt sich nach einem Reset des
  XRPL-Testnets selbst, statt bei jedem Sync zu scheitern, bis die Tabelle von Hand geleert wird
- Die Zahlungsseite erklärt jetzt eine eingegangene Zahlung, die die Bestellung nicht begleicht —
  falscher Herausgeber oder zu geringer Betrag — samt offenem Restbetrag
- Betrag auf der Zahlungsseite korrigiert: die Handlungsaufforderung rundete die Quote auf zwei
  Nachkommastellen, obwohl sie mit fünf ausgewiesen wird — wer genau den angezeigten Betrag zahlte,
  konnte damit unterzahlen und die Bestellung blieb offen, besonders bei kleinen Bestellwerten
- Deutsche Zahlungsseite korrigiert: dort stand der Platzhalter statt des Betrags
- Benötigt hardcastle/ledger-direct-core 0.4

# 1.1.0
- Shopware-6.7-Kompatibilität: Payment-Handler auf die neue `AbstractPaymentHandler`-API migriert
- Doctrine-DBAL-4-Parametertypen korrigiert und entferntes `fetchAll()` durch `fetchAllAssociative()` ersetzt
- Storefront-Controller korrigiert (veralteten `setTwig`-Service-Aufruf entfernt)
- Import der QR-Code-Bibliothek im Storefront-JavaScript korrigiert
- Zahlungs-Metadaten korrigiert: `base_asset` und `quote_currency` ergänzt, `pairing` spiegelt jetzt das tatsächliche Asset
- Ungenutzten `TokenPaymentHandler` entfernt
- Preisermittlung, XRPL-Zugriff, Transaktions-Sync und Destination-Tags kommen jetzt aus der
  gemeinsamen Bibliothek `hardcastle/ledger-direct-core` statt aus plugin-eigenen Kopien
- Zahlungsdatensätze folgen dem Cross-Plugin-Schema v1: `version` wird zu `schema_version`,
  `delivered_amount` zu `amount_paid`, und ein Angebot trägt jetzt ein `expiry`
- Destination-Tags kommen aus einem atomaren Zähler je Ziel-Account und nutzen den vollen
  vorzeichenlosen 32-Bit-Bereich des XRPL; die Spalten `destination_tag` und `ledger_index`
  wurden entsprechend verbreitert
- Wechselkurse werden im Object-Cache von Shopware zwischengespeichert, ein kurzer Ausfall der
  Kursquellen unterbricht den Checkout damit nicht mehr
- Neue Einstellungen: RLUSD/USDC lassen sich abschalten, die Gültigkeit eines Kursangebots ist
  konfigurierbar
- Testnet-/Mainnet-Umschalter korrigiert: er las einen Konfigurationsschlüssel, der nie
  gespeichert wurde, und blieb dadurch immer im Testnet
- Ob eine Ledger-Zahlung eine Bestellung begleicht, entscheidet jetzt die `SettlementPolicy` des Cores
  (XRP mit 0,15 % Toleranz, Token exakt vom quotierten Issuer); ein gleichnamiger Token eines anderen
  Issuers gilt nicht mehr als bezahlt. Benötigt `hardcastle/ledger-direct-core` 0.2

# 1.0.0
- Erstveröffentlichung: XRP-, RLUSD- und USDC-Zahlungen direkt über das XRP Ledger annehmen
