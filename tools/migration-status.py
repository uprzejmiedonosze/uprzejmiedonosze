#!/usr/bin/env python3
"""Dashboard migracji szyfrowania (W1): ile kont, ile w kolejce, ile już w v2.

Czyta store.sqlite tylko do odczytu (przez ssh, w kontenerze webapp jako www-data), zapisuje stronę HTML i otwiera ją w przeglądarce.
Na stronie są wyłącznie liczby – żadnych e-maili ani danych kont.

    tools/migration-status.py              # prod
    tools/migration-status.py --watch 5    # odświeżaj co 5 minut (Ctrl-C kończy)
    tools/migration-status.py --apps       # dolicz zgłoszenia (pełny skan bazy, uruchamiaj poza szczytem)
    tools/migration-status.py --staging
    tools/migration-status.py --db plik.sqlite   # lokalna baza
"""

import argparse
import base64
import json
import os
import subprocess
import sys
import tempfile
import time
import webbrowser
from datetime import datetime
from pathlib import Path

HOST = "uprzejmiedonosze.net"
CONTAINER_DB = f"/var/www/{HOST}/db/store.sqlite"  # ta sama ścieżka w kontenerach prod i staging

# Baza na serwerze działa w trybie WAL: kto pierwszy ją otworzy, ten zostaje właścicielem plików -wal/-shm.
# Otwarcie z konta ssh (nawet `sqlite3 -readonly`) potrafi więc zablokować zapis całej aplikacji
# ("attempt to write a readonly database"). Dlatego zapytania wykonuje PHP w kontenerze, jako www-data.
REMOTE_PHP = """<?php
$db = new SQLite3(%s, SQLITE3_OPEN_READONLY);
$db->busyTimeout(10000);
foreach (json_decode(base64_decode('%s')) as $sql) {
    echo $db->querySingle($sql), "\\n";
}
"""

ACCOUNTS_SQL = """
SELECT json_object(
  'users',     count(*),
  'migrated',  total(k.migrated_at IS NOT NULL),
  'queued',    total(k.migrated_at IS NULL AND q.email IS NOT NULL),
  'retry',     total(k.email IS NOT NULL AND k.migrated_at IS NULL AND q.email IS NULL),
  'no_key',    total(k.email IS NULL)
) FROM users u
LEFT JOIN user_keys k ON k.email = u.key
LEFT JOIN key_migrations q ON q.email = u.key;
"""

DAYS_SQL = """
SELECT json_group_array(json_object('day', day, 'n', n)) FROM (
  SELECT substr(migrated_at, 1, 10) AS day, count(*) AS n FROM user_keys
  WHERE migrated_at IS NOT NULL GROUP BY 1 ORDER BY 1 DESC LIMIT 30
);
"""

APPS_SQL = """
SELECT json_object(
  'v2',    total(json_extract(value, '$.encrypted') = 'v2'),
  'v1',    total(json_extract(value, '$.encrypted') IS NOT NULL AND json_extract(value, '$.encrypted') != 'v2'),
  'plain', total(json_extract(value, '$.encrypted') IS NULL)
) FROM applications;
"""


def query(args):
    statements = [ACCOUNTS_SQL, DAYS_SQL] + ([APPS_SQL] if args.apps else [])
    statements = [sql.strip().rstrip(";") for sql in statements]
    if args.db:
        cmd = ["sqlite3", "-readonly", args.db]
        payload = "".join(f"{sql};\n" for sql in statements)
    else:
        env = "staging" if args.staging else "prod"
        cmd = ["ssh", HOST, f"docker exec -i -u www-data $(docker ps -qf name={env}-webapp-srv) php"]
        encoded = base64.b64encode(json.dumps(statements).encode()).decode()
        payload = REMOTE_PHP % (repr(CONTAINER_DB), encoded)
    result = subprocess.run(cmd, input=payload, capture_output=True, text=True, timeout=900)
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or result.stdout.strip() or f"kod wyjścia {result.returncode}")
    rows = [json.loads(line) for line in result.stdout.splitlines() if line.strip()]
    accounts = {key: int(value) for key, value in rows[0].items()}
    apps = {key: int(value) for key, value in rows[2].items()} if args.apps else None
    return accounts, rows[1], apps


def num(value):
    return f"{value:,}".replace(",", " ")


def pct(value, total):
    if not total:
        return "0%"
    share = 100 * value / total
    if 0 < share < 0.1:
        return "<0,1%"
    if 99.9 < share < 100:
        return ">99,9%"
    return f"{share:.1f}%".replace(".", ",")


def stacked(parts, total):
    """parts: [(klasa, etykieta, liczba)] – pasek i legenda z liczbami."""
    bar = "".join(
        f'<i class="{cls}" style="flex-grow:{n}" title="{label}: {num(n)} ({pct(n, total)})"></i>'
        for cls, label, n in parts if n
    )
    legend = "".join(
        f'<li><i class="{cls}"></i>{label}<b>{num(n)}</b><span>{pct(n, total)}</span></li>'
        for cls, label, n in parts
    )
    return f'<div class="bar">{bar}</div><ul>{legend}</ul>'


def render(accounts, days, apps, source, refresh):
    users = accounts["users"]
    tiles = "".join(
        f"<div><span>{label}</span><b>{num(value)}</b><small>{hint}</small></div>"
        for label, value, hint in [
            ("Kont ogółem", users, "w tabeli users"),
            ("W kolejce", accounts["queued"], "migracja najbliższej nocy"),
            ("Już w v2", accounts["migrated"], pct(accounts["migrated"], users) + " kont"),
        ]
    )
    bar = stacked([
        ("v2", "w v2", accounts["migrated"]),
        ("queued", "w kolejce", accounts["queued"]),
        ("retry", "do ponowienia", accounts["retry"]),
        ("rest", "bez klucza (nie logowały się)", accounts["no_key"]),
    ], users)

    peak = max((d["n"] for d in days), default=0)
    daily = "".join(
        f'<tr><th>{d["day"]}</th><td><i style="width:{100 * d["n"] / peak:.1f}%"></i></td><td>{num(d["n"])}</td></tr>'
        for d in days
    ) or '<tr><td>Jeszcze żadne konto nie przeszło na v2.</td></tr>'

    apps_html = ""
    if apps:
        total = sum(apps.values())
        apps_html = f"<h2>Zgłoszenia ({num(total)})</h2>" + stacked([
            ("v2", "w v2", apps["v2"]),
            ("queued", "w v1", apps["v1"]),
            ("rest", "niezaszyfrowane", apps["plain"]),
        ], total)

    meta = f'<meta http-equiv="refresh" content="{refresh}">' if refresh else ""
    return f"""<!doctype html>
<html lang="pl"><head><meta charset="utf-8">{meta}
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Migracja szyfrowania – {source}</title>
<style>
:root {{ color-scheme: light dark; --bg:#fcfcfb; --ink:#0b0b0b; --muted:#52514e; --line:#e1e0d9;
  --v2:#2a78d6; --queued:#eda100; --retry:#e34948; --rest:#c3c2b7; }}
@media (prefers-color-scheme: dark) {{ :root {{ --bg:#1a1a19; --ink:#fff; --muted:#c3c2b7; --line:#2c2c2a;
  --v2:#3987e5; --queued:#c98500; --retry:#e66767; --rest:#52514e; }} }}
body {{ font:15px/1.4 system-ui, sans-serif; background:var(--bg); color:var(--ink); max-width:640px; margin:32px auto; padding:0 16px; }}
h1 {{ font-size:20px; margin:0; }} h2 {{ font-size:15px; margin:32px 0 12px; }}
p, small, li span, .tiles span {{ color:var(--muted); }}
.tiles {{ display:grid; grid-template-columns:repeat(3, 1fr); gap:12px; margin:20px 0; }}
.tiles div {{ border:1px solid var(--line); border-radius:8px; padding:12px; display:flex; flex-direction:column; }}
.tiles b {{ font-size:32px; }}
.bar {{ display:flex; gap:2px; height:20px; border-radius:4px; overflow:hidden; }}
.bar i {{ min-width:3px; flex-basis:0; }}
.v2 {{ background:var(--v2); }} .queued {{ background:var(--queued); }} .retry {{ background:var(--retry); }} .rest {{ background:var(--rest); }}
ul {{ list-style:none; padding:0; }} li {{ display:flex; align-items:center; gap:8px; padding:3px 0; }}
li i {{ width:10px; height:10px; border-radius:2px; }} li b {{ margin-left:auto; }} li span {{ width:56px; text-align:right; }}
table {{ width:100%; border-collapse:collapse; font-variant-numeric:tabular-nums; }}
th {{ text-align:left; font-weight:normal; color:var(--muted); width:110px; }}
td {{ padding:3px 0; }} td:last-child {{ text-align:right; width:64px; }}
td i {{ display:block; height:12px; min-width:2px; background:var(--v2); border-radius:0 4px 4px 0; }}
</style></head><body>
<h1>Migracja szyfrowania – {source}</h1>
<p>Stan z {datetime.now():%Y-%m-%d %H:%M}</p>
<div class="tiles">{tiles}</div>
{bar}
{apps_html}
<h2>Konta oznaczone jako v2, według dnia</h2>
<table>{daily}</table>
<p>„W v2” obejmuje też nowe konta, które nie miały czego migrować. „Do ponowienia” to konta z kluczem,
których nie udało się w pełni przepisać – wrócą do kolejki przy kolejnej wizycie. Kolejkę przetwarza cron o 3:45.</p>
</body></html>"""


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--staging", action="store_true")
    parser.add_argument("--db", help="lokalny plik SQLite zamiast serwera")
    parser.add_argument("--apps", action="store_true", help="policz też zgłoszenia (wolne)")
    parser.add_argument("--watch", type=int, metavar="MIN", help="odświeżaj co MIN minut")
    parser.add_argument("--no-open", action="store_true")
    parser.add_argument("--out", default=os.path.join(tempfile.gettempdir(), "ud-migracja.html"))
    args = parser.parse_args()
    if args.watch is not None and args.watch < 1:
        parser.error("--watch: co najmniej 1 minuta")

    source = args.db and Path(args.db).name or ("staging" if args.staging else "prod")
    out = Path(args.out).resolve()
    opened = args.no_open
    while True:
        try:
            accounts, days, apps = query(args)
        except (RuntimeError, subprocess.TimeoutExpired) as error:
            print(f"Błąd odczytu bazy: {error}", file=sys.stderr)
            if not args.watch:
                return 1
        else:
            out.write_text(render(accounts, days, apps, source, args.watch and args.watch * 60), encoding="utf-8")
            print(f"{datetime.now():%H:%M} konta: {accounts['users']}, w kolejce: {accounts['queued']}, "
                  f"w v2: {accounts['migrated']}, do ponowienia: {accounts['retry']} → {out}")
            if not opened:
                webbrowser.open(out.as_uri())
                opened = True
        if not args.watch:
            return 0
        time.sleep(args.watch * 60)


if __name__ == "__main__":
    try:
        sys.exit(main())
    except KeyboardInterrupt:
        sys.exit(0)
