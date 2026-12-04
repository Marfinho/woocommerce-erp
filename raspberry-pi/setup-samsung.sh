#!/usr/bin/env bash
#
# Richtet den Samsung SCX-4200 (A4-Laser, USB) als CUPS-Drucker
# "samsung_a4" für die Lieferscheine ein.
#
# - installiert CUPS und den Treiber printer-driver-splix (SPL-Protokoll),
# - sucht den Drucker am USB und das passende splix-PPD,
# - legt die Queue samsung_a4 an bzw. aktualisiert sie: A4, 600 dpi,
#   einseitig, aktiviert, nimmt Aufträge an,
# - setzt sie bewusst NICHT als Standarddrucker.
#
# Erneut ausführen ist unbedenklich (idempotent): Pakete werden nur
# installiert, wenn sie fehlen; lpadmin ändert eine vorhandene Queue,
# statt eine zweite anzulegen. Der bestehende Etikettendrucker bleibt
# unberührt.
#
# Aufruf (im raspberry-pi-Ordner des Checkouts):
#   sudo ./setup-samsung.sh             # einrichten
#   sudo ./setup-samsung.sh --testseite # einrichten und CUPS-Testseite drucken
#
# Übersteuern, falls die Erkennung nicht greift:
#   QUEUE=samsung_a4                       Name der CUPS-Queue
#   DEVICE_URI=usb://Samsung/SCX-4200%20Series  (aus: lpinfo -v)
#   PPD_MODEL=<Eintrag aus: lpinfo -m | grep -i scx-4200>
set -euo pipefail

QUEUE="${QUEUE:-samsung_a4}"
DEVICE_URI="${DEVICE_URI:-}"
PPD_MODEL="${PPD_MODEL:-}"
TESTSEITE=0

for arg in "$@"; do
	case "$arg" in
		--testseite|--test) TESTSEITE=1 ;;
		-h|--help) sed -n '2,25p' "$0"; exit 0 ;;
		*) echo "Unbekannte Option: $arg (siehe --help)" >&2; exit 2 ;;
	esac
done

step()  { printf '\n==> %s\n' "$1"; }
ok()    { printf '    ✓ %s\n' "$1"; }
warn()  { printf '    ! %s\n' "$1"; }
fail()  { printf '✗ %s\n' "$1" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || fail "Bitte mit sudo ausführen: sudo $0"
command -v apt-get >/dev/null 2>&1 || fail "apt-get fehlt - das Skript ist für Raspberry Pi OS gedacht."

# -----------------------------------------------------------------------
step "Pakete: cups, printer-driver-splix"
# -----------------------------------------------------------------------
fehlend=()
for paket in cups printer-driver-splix; do
	if dpkg-query -W -f='${Status}' "$paket" 2>/dev/null | grep -q "install ok installed"; then
		ok "$paket ist installiert"
	else
		fehlend+=("$paket")
	fi
done
if [ "${#fehlend[@]}" -gt 0 ]; then
	apt-get update -qq
	DEBIAN_FRONTEND=noninteractive apt-get install -y "${fehlend[@]}"
	ok "installiert: ${fehlend[*]}"
fi
systemctl enable --now cups >/dev/null 2>&1 || true

# Der Benutzer, der das Skript per sudo aufruft, darf Queues verwalten.
if [ -n "${SUDO_USER:-}" ] && ! id -nG "$SUDO_USER" | grep -qw lpadmin; then
	usermod -aG lpadmin "$SUDO_USER"
	ok "$SUDO_USER zur Gruppe lpadmin hinzugefügt (wirkt nach neuer Anmeldung)"
fi

# -----------------------------------------------------------------------
step "Drucker am USB suchen"
# -----------------------------------------------------------------------
if [ -z "$DEVICE_URI" ]; then
	# lpinfo braucht ein paar Sekunden, bis die USB-Backends geantwortet haben.
	DEVICE_URI="$(lpinfo -v 2>/dev/null | awk '$2 ~ /^usb:\/\// && tolower($2) ~ /scx-?4200/ { print $2; exit }')"
fi
if [ -z "$DEVICE_URI" ]; then
	echo "    Gefundene Geräte (lpinfo -v):" >&2
	lpinfo -v 2>/dev/null | sed 's/^/      /' >&2 || true
	fail "Kein Samsung SCX-4200 am USB gefunden. Eingeschaltet und angesteckt? Sonst DEVICE_URI=... setzen."
fi
ok "Gerät: $DEVICE_URI"

# -----------------------------------------------------------------------
step "Treiber (PPD) aus splix suchen"
# -----------------------------------------------------------------------
if [ -z "$PPD_MODEL" ]; then
	PPD_MODEL="$(lpinfo -m 2>/dev/null | awk 'tolower($0) ~ /scx-?4200/ { print $1; exit }')"
fi
[ -n "$PPD_MODEL" ] || fail "Kein PPD für den SCX-4200 gefunden (lpinfo -m | grep -i 4200). Ist printer-driver-splix installiert?"
ok "PPD: $PPD_MODEL"

# -----------------------------------------------------------------------
step "Queue $QUEUE anlegen bzw. aktualisieren"
# -----------------------------------------------------------------------
if lpstat -p "$QUEUE" >/dev/null 2>&1; then
	ok "Queue $QUEUE gibt es schon - Einstellungen werden aktualisiert"
fi

lpadmin -p "$QUEUE" \
	-v "$DEVICE_URI" \
	-m "$PPD_MODEL" \
	-D "Samsung SCX-4200 (A4, Lieferscheine)" \
	-L "Packtisch" \
	-o printer-error-policy=retry-job \
	-E

# Vorgaben: A4, 600 dpi, einseitig. Namen der Optionen je nach PPD
# verschieden - was das PPD nicht kennt, wird still übergangen.
for opt in PageSize=A4 media=A4 sides=one-sided Resolution=600dpi Duplex=None; do
	lpadmin -p "$QUEUE" -o "$opt" >/dev/null 2>&1 || warn "Option $opt nicht gesetzt"
done

cupsenable "$QUEUE"
cupsaccept "$QUEUE"
ok "Queue $QUEUE ist aktiv und nimmt Aufträge an"

standard="$(lpstat -d 2>/dev/null | awk -F': ' '{ print $2 }')"
if [ "$standard" = "$QUEUE" ]; then
	warn "$QUEUE ist Standarddrucker - das war vorher schon so; bitte bei Bedarf mit 'lpadmin -d <anderer>' ändern."
else
	ok "nicht als Standarddrucker gesetzt (Standard: ${standard:-keiner})"
fi

if [ "$TESTSEITE" -eq 1 ]; then
	step "Testseite drucken"
	if [ -f /usr/share/cups/data/testprint ]; then
		lp -d "$QUEUE" -o media=A4 /usr/share/cups/data/testprint
	else
		warn "CUPS-Testseite nicht gefunden - stattdessen: lp -d $QUEUE testseite.pdf"
	fi
fi

cat <<EOF

Fertig. Nächste Schritte (README, Abschnitt "Lieferschein-Drucker (A4)"):
  1. Testen:            lp -d $QUEUE testseite.pdf
  2. Im ERP:            Profilmenü → Etikettendrucker → Drucker "a4" anlegen, Token kopieren
  3. Client-Instanz:    /opt/haster-print/a4.env aus .env.a4.example anlegen
                        sudo systemctl enable --now haster-print@a4
  4. Einstellungen:     "Lieferschein automatisch drucken" einschalten
EOF
