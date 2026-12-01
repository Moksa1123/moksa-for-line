"""Compile the bundled translations: languages/<domain>-<locale>.mo and, for
each script that uses wp.i18n, the JSON WordPress reads for it.

    python bin/make-translations.py

Needs polib (pip install polib). Run after any change to a .po or to the
strings in a script. Fails when a .po has an untranslated or fuzzy entry.
"""
import hashlib
import json
import pathlib
import re
import sys

import polib

ROOT = pathlib.Path(__file__).resolve().parent.parent
DOMAIN = 'moksa-for-line'
LANG = ROOT / 'languages'
# Scripts registered with wp_set_script_translations(), relative to the plugin.
SCRIPTS = ['assets/js/pay-blocks.js']
CALL = re.compile(r"""\b(?:__|_x|_n|_nx)\(\s*(['"])((?:\\.|(?!\1).)*)\1""")

failed = False
for po_path in sorted(LANG.glob(DOMAIN + '-*.po')):
    locale = po_path.stem[len(DOMAIN) + 1:]
    po = polib.pofile(str(po_path), wrapwidth=0)
    bad = [e.msgid for e in po if not e.obsolete and (not e.translated() or 'fuzzy' in e.flags)]
    if bad:
        failed = True
        print(f'{po_path.name}: {len(bad)} untranslated or fuzzy, e.g. {bad[:3]}', file=sys.stderr)
        continue

    mo_path = po_path.with_suffix('.mo')
    po.save_as_mofile(str(mo_path))
    print(f'{mo_path.name}: {len(po.translated_entries())} strings')

    by_id = {e.msgid: e for e in po if not e.obsolete}
    plural = po.metadata.get('Plural-Forms', 'nplurals=1; plural=0;')
    for rel in SCRIPTS:
        src = (ROOT / rel).read_text(encoding='utf-8')
        data = {'': {'domain': 'messages', 'lang': locale, 'plural-forms': plural}}
        for m in CALL.finditer(src):
            msgid = m.group(2).encode('utf-8').decode('unicode_escape').encode('latin-1').decode('utf-8')
            entry = by_id.get(msgid)
            if entry is None:
                failed = True
                print(f'{rel}: "{msgid}" is not in {po_path.name}', file=sys.stderr)
                continue
            if entry.msgid_plural:
                data[msgid] = [entry.msgstr_plural[k] for k in sorted(entry.msgstr_plural)]
            else:
                data[msgid] = [entry.msgstr]
        name = f'{DOMAIN}-{locale}-{hashlib.md5(rel.encode()).hexdigest()}.json'
        doc = {'domain': 'messages', 'locale_data': {'messages': data}}
        (LANG / name).write_text(json.dumps(doc, ensure_ascii=False, separators=(',', ':')) + '\n', encoding='utf-8', newline='\n')
        print(f'{name}: {len(data) - 1} strings ({rel})')

sys.exit(1 if failed else 0)
