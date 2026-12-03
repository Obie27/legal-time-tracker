#!/usr/bin/env python3
"""Builds SCOPE.pdf from SCOPE.md: a tiny Markdown-to-HTML step, then headless Chrome prints it on A4.
Usage: python3 docs/build-scope-pdf.py   (needs Google Chrome; handles only the Markdown that SCOPE.md uses)"""
import html, os, re, subprocess, tempfile

here = os.path.dirname(os.path.abspath(__file__))
inline = lambda t: re.sub(r'`([^`]+)`', r'<code>\1</code>', re.sub(r'\*\*([^*]+)\*\*', r'<strong>\1</strong>', html.escape(t, quote=False)))
out, lines, i = [], open(os.path.join(here, 'SCOPE.md'), encoding='utf-8').read().split('\n'), 0
while i < len(lines):
    l = lines[i]
    if l.startswith('# '): out.append(f'<h1>{inline(l[2:])}</h1>')
    elif l.startswith('## '): out.append(f'<h2>{inline(l[3:])}</h2>')
    elif l.startswith('|'):
        rows = []
        while i < len(lines) and lines[i].startswith('|'):
            if not re.match(r'^\|[-| ]+\|$', lines[i]): rows.append([c.strip() for c in lines[i].strip('|').split('|')])
            i += 1
        i -= 1
        out.append('<table><tr>' + ''.join(f'<th>{inline(c)}</th>' for c in rows[0]) + '</tr>' +
                   ''.join('<tr>' + ''.join(f'<td>{inline(c)}</td>' for c in r) + '</tr>' for r in rows[1:]) + '</table>')
    elif re.match(r'^(- |\d+\. )', l):
        tag = 'ul' if l.startswith('- ') else 'ol'
        items = []
        while i < len(lines) and re.match(r'^(- |\d+\. )', lines[i]):
            items.append('<li>' + inline(re.sub(r'^(- |\d+\. )', '', lines[i])) + '</li>')
            i += 1
        i -= 1
        out.append(f'<{tag}>' + ''.join(items) + f'</{tag}>')
    elif l.strip(): out.append(f'<p>{inline(l)}</p>')
    i += 1

css = '''@page { size: A4; margin: 9mm 10mm }
body { font: 7.4pt/1.28 Helvetica, Arial, sans-serif; color: #1b2433 }
h1 { font-size: 13pt; margin: 0 0 2px } h2 { font-size: 8.6pt; margin: 6px 0 2px; border-bottom: 1px solid #c9a96a; color: #1b2a4a }
p { margin: 2px 0 } ul, ol { margin: 2px 0; padding-left: 14px } li { margin: 0 }
table { border-collapse: collapse; width: 100% } th, td { border: 1px solid #d5d9e0; padding: 1.5px 4px; vertical-align: top; text-align: left }
th { background: #eef0f4 } td:first-child { width: 17%; white-space: nowrap } code { font: 6.8pt Menlo, monospace }'''
page = f'<!doctype html><meta charset="utf-8"><title>Legal Time Tracker: scope</title><style>{css}</style>' + '\n'.join(out)
with tempfile.TemporaryDirectory() as d:
    src = os.path.join(d, 'scope.html')
    open(src, 'w', encoding='utf-8').write(page)
    subprocess.run(['/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '--headless=new', '--disable-gpu', '--no-pdf-header-footer',
                    f'--print-to-pdf={os.path.join(here, "SCOPE.pdf")}', 'file://' + src], check=True, capture_output=True)
print('wrote docs/SCOPE.pdf')
