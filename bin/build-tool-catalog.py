#!/usr/bin/env python3
"""Builds the MCP tool catalog of the documentation from the PHP sources.

Reads every `new ToolDefinition(...)` and `new PromptDefinition(...)` of classes/Tool/*.php and
classes/Mcp/Compact/*.php, without running PHP: tool name, title, rights (Capability::X, main and
alsoRequires), readOnly / destructive / idempotent flags, presence of a `dry_run` argument, and
whether the history records its writes (the rule of classes/History/UndoPolicy.php).

The one-line descriptions and the domain of each tool come from docs/tool-catalog.json.
The script fails when a tool has no description there, or when that file names a tool that no
longer exists, so the documentation cannot drift from the code silently.

It rewrites, between their markers:
  - docs/index.html: the JSON catalog (<script id="mcp-tool-catalog">), the tool reference
    tables, the prompt table and the tool counts;
  - README.md: the tool counts.

Usage:
  python3 bin/build-tool-catalog.py           # rewrite the files
  python3 bin/build-tool-catalog.py --check   # exit 1 if a file is not up to date (CI)
"""

from __future__ import annotations

import html
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
TOOL_SOURCES = sorted((ROOT / 'classes' / 'Tool').glob('*.php')) + sorted((ROOT / 'classes' / 'Mcp' / 'Compact').glob('*.php'))
CAPABILITY_FILE = ROOT / 'classes' / 'Security' / 'Capability.php'
DESCRIPTIONS_FILE = ROOT / 'docs' / 'tool-catalog.json'
HTML_FILE = ROOT / 'docs' / 'index.html'
ADMIN_CONTROLLER = ROOT / 'classes' / 'Controller' / 'Admin' / 'McpAdminController.php'
README_FILE = ROOT / 'README.md'

# Positional parameters of ToolDefinition::__construct() and PromptDefinition::__construct().
TOOL_PARAMS = ['name', 'title', 'description', 'properties', 'required', 'capability', 'handler',
               'readOnly', 'destructive', 'idempotent', 'logArguments', 'alsoRequires', 'undoable']
PROMPT_PARAMS = ['name', 'title', 'description', 'arguments', 'rights', 'builder']

# Tools offered only on some shops (see McpServerFactory::buildRegistry()).
AVAILABILITY = {
    'PrettyBlocksReadTools.php': 'prettyblocks',
    'PrettyBlocksWriteTools.php': 'prettyblocks',
    'PrettyBlocksComposeTools.php': 'prettyblocks',
    'PrettyBlocksTranslationTools.php': 'prettyblocks',
    'OrderLineTools.php': 'prestashop_9.0_9.1',
    'CompactToolList.php': 'compact_mode',
}
AVAILABILITY_LABELS = {
    'always': 'always',
    'prettyblocks': 'if PrettyBlocks is active',
    'prestashop_9.0_9.1': 'PrestaShop 8.1 to 9.1 only',
    'compact_mode': 'compact mode only',
}

REVERT_TOOL = 'change_revert'
COMPACT_RUNNERS = {'shop_run_read_tool', 'shop_run_write_tool'}


class SourceError(Exception):
    pass


def skip_string(text: str, i: int) -> int:
    """Index just after the PHP string literal starting at text[i]."""
    quote = text[i]
    i += 1
    while i < len(text):
        if text[i] == '\\':
            i += 2
            continue
        if text[i] == quote:
            return i + 1
        i += 1
    raise SourceError('unterminated string')


def strip_comments(text: str) -> str:
    """The PHP source without its comments (strings kept as they are)."""
    out = []
    i = 0
    while i < len(text):
        c = text[i]
        if c in '\'"':
            end = skip_string(text, i)
            out.append(text[i:end])
            i = end
        elif text.startswith('//', i) or (c == '#' and not text.startswith('#[', i)):
            end = text.find('\n', i)
            i = len(text) if end < 0 else end
        elif text.startswith('/*', i):
            end = text.index('*/', i) + 2
            out.append('\n' * text.count('\n', i, end))  # keeps the line numbers of the errors
            i = end
        else:
            out.append(c)
            i += 1
    return ''.join(out)


def call_arguments(text: str, start: int) -> tuple[list[str], int]:
    """Splits the arguments of the call whose '(' is at text[start]. Returns (arguments, end index)."""
    depth = 0
    i = start
    args: list[str] = []
    current_start = start + 1
    while i < len(text):
        c = text[i]
        if c in '\'"':
            i = skip_string(text, i)
            continue
        if c in '([{':
            depth += 1
        elif c in ')]}':
            depth -= 1
            if depth == 0:
                last = text[current_start:i]
                if last.strip():
                    args.append(last)
                return [a.strip() for a in args], i
        elif c == ',' and depth == 1:
            args.append(text[current_start:i])
            current_start = i + 1
        i += 1
    raise SourceError('unbalanced call')


def bind(args: list[str], params: list[str]) -> dict[str, str]:
    bound: dict[str, str] = {}
    position = 0
    for arg in args:
        named = re.match(r'^([a-zA-Z_]\w*)\s*:(?!:)\s*(.*)$', arg, re.S)
        if named and named.group(1) in params:
            bound[named.group(1)] = named.group(2).strip()
        else:
            bound[params[position]] = arg
            position += 1
    return bound


def php_constants() -> dict[tuple[str, str], str]:
    """(ClassName, CONST) => string value, for every string constant of classes/."""
    constants: dict[tuple[str, str], str] = {}
    for path in (ROOT / 'classes').rglob('*.php'):
        source = path.read_text(encoding='utf-8')
        for match in re.finditer(r"const\s+([A-Z_][A-Z0-9_]*)\s*=\s*'([^']*)'\s*;", source):
            constants[(path.stem, match.group(1))] = match.group(2)
    return constants


def string_value(expression: str, file_class: str, constants: dict[tuple[str, str], str]) -> str:
    """Value of a PHP string expression made of literals and class constants joined by '.'."""
    parts = []
    for token in re.findall(r"'(?:[^'\\]|\\.)*'|\"(?:[^\"\\]|\\.)*\"|[\\\w]+::[A-Z_][A-Z0-9_]*|\S", expression):
        if token[0] in '\'"':
            parts.append(token[1:-1].replace("\\'", "'").replace('\\"', '"'))
        elif '::' in token:
            cls, const = token.rsplit('::', 1)
            cls = file_class if cls in ('self', 'static') else cls.split('\\')[-1]
            parts.append(constants.get((cls, const), '{' + const + '}'))
        elif token == '.':
            continue
        else:
            parts.append('{?}')
    return ''.join(parts)


def capabilities() -> dict[str, dict[str, str]]:
    """Capability case => {value, group, permission}."""
    source = CAPABILITY_FILE.read_text(encoding='utf-8')
    cases = dict(re.findall(r"case\s+([A-Z_]+)\s*=\s*'([^']+)';", source))

    def match_block(function: str) -> dict[str, str]:
        body = re.search(r'function ' + function + r'\(\).*?return match \(\$this\) \{(.*?)\n        \};', source, re.S)
        if body is None:
            raise SourceError('Capability::' + function + '() not found')
        result: dict[str, str] = {}
        for arm in re.finditer(r'((?:self::[A-Z_]+,?\s*)+)=>\s*\'([^\']+)\'', body.group(1)):
            for case in re.findall(r'self::([A-Z_]+)', arm.group(1)):
                result[case] = arm.group(2)
        return result

    groups = match_block('group')
    permissions = match_block('permission')
    tabs = match_block('tabClassName')
    labels = dict(re.findall(r"self::([A-Z_]+) => '([^']+)',", re.search(r'function label\(\).*?\n    \}', source, re.S).group(0)))
    defaults = set(re.findall(r'self::([A-Z_]+)', re.search(r'function defaults\(\).*?\n    \}', source, re.S).group(0)))
    catalog = set(re.findall(r'self::([A-Z_]+)', re.search(r'\$catalog = \[(.*?)\];', source, re.S).group(1))) | defaults
    sensitive_source = (ROOT / 'classes' / 'Admin' / 'SensitiveRight.php').read_text(encoding='utf-8')
    highlighted = set(re.findall(r'Capability::([A-Z_]+)', re.search(r'BUILT_IN = \[(.*?)\];', sensitive_source, re.S).group(1)))
    return {case: {
        'value': value,
        'group': groups[case],
        'permission': permissions.get(case, 'read'),
        'tab': tabs[case],
        'label': labels[case],
        # The "sensitive" mark of the back office (classes/Admin/SensitiveRight.php).
        'sensitive': permissions.get(case, 'read') == 'delete' or case in highlighted,
        'presets': ['read'] * (case in defaults) + ['catalog'] * (case in catalog) + ['full'],
    } for case, value in cases.items()}


def rights_of(expression: str, caps: dict[str, dict[str, str]]) -> list[str]:
    found = re.findall(r'Capability::([A-Z_]+)', expression)
    unknown = [case for case in found if case not in caps]
    if unknown:
        raise SourceError('unknown capability ' + ', '.join(unknown))
    if expression.strip() not in ('', 'null', '[]') and not found:
        raise SourceError('right not understood: ' + expression)
    return [caps[case]['value'] for case in found]


def records_in_history(name: str, read_only: bool, undoable: str | None, rights: list[str], caps_by_value: dict[str, dict[str, str]]) -> bool | None:
    """Same rule as History\\UndoPolicy::records(), plus change_revert, recorded by History\\ChangeReverter."""
    if name in COMPACT_RUNNERS:
        return None  # The tool they run decides.
    if name == REVERT_TOOL:
        return True  # Not by UndoPolicy: ChangeReverter records the undo itself, so it can be undone too.
    if read_only or undoable == 'false':
        return False
    if undoable == 'true':
        return True
    for right in rights:
        if caps_by_value[right]['group'] == 'orders' or right == 'cache.clear':
            return False
    return True


def parse_sources() -> tuple[list[dict], list[dict]]:
    caps = capabilities()
    caps_by_value = {c['value']: c for c in caps.values()}
    constants = php_constants()
    tools: list[dict] = []
    prompts: list[dict] = []
    for path in TOOL_SOURCES:
        source = strip_comments(path.read_text(encoding='utf-8'))
        for kind, params in (('ToolDefinition', TOOL_PARAMS), ('PromptDefinition', PROMPT_PARAMS)):
            for match in re.finditer(r'new\s+' + kind + r'\s*\(', source):
                where = f'{path.relative_to(ROOT)}:{source.count(chr(10), 0, match.start()) + 1}'
                try:
                    args, _ = call_arguments(source, match.end() - 1)
                    bound = bind(args, params)
                    name = string_value(bound['name'], path.stem, constants)
                    title = string_value(bound['title'], path.stem, constants)
                    if not re.fullmatch(r'[a-z0-9_]+', name):
                        raise SourceError('tool name not understood: ' + bound['name'])
                    if kind == 'ToolDefinition':
                        rights = rights_of(bound.get('capability', 'null'), caps) + rights_of(bound.get('alsoRequires', '[]'), caps)
                        read_only = bound.get('readOnly', 'true') != 'false'
                        properties = bound['properties']
                        if properties.startswith('$properties'):
                            # Built just before the call (compact runners): look back in the method.
                            method = source[source.rfind('function', 0, match.start()):match.start()]
                            properties = method
                        tools.append({
                            'name': name,
                            'title': title,
                            'rights': rights,
                            'read_only': read_only,
                            'destructive': bound.get('destructive', 'false') == 'true',
                            'idempotent': bound.get('idempotent', 'true') != 'false',
                            'dry_run': "'dry_run'" in properties,
                            'recorded_in_history': records_in_history(name, read_only, bound.get('undoable'), rights, caps_by_value),
                            'availability': AVAILABILITY.get(path.name, 'always'),
                            'source': str(path.relative_to(ROOT)),
                        })
                    else:
                        arguments = [{'name': a, 'required': r == 'true'} for a, r in re.findall(
                            r"\[\s*'name'\s*=>\s*'([a-z_]+)'.*?'required'\s*=>\s*(true|false)\s*\]", bound['arguments'], re.S)]
                        prompts.append({
                            'name': name,
                            'title': title,
                            'arguments': arguments,
                            'rights': rights_of(bound['rights'], caps),
                            'availability': AVAILABILITY.get(path.name, 'always'),
                            'source': str(path.relative_to(ROOT)),
                        })
                except (SourceError, KeyError, ValueError, IndexError) as error:
                    raise SystemExit(f'{where}: {kind}: {error}')
    names = [tool['name'] for tool in tools]
    duplicates = sorted({name for name in names if names.count(name) > 1})
    if duplicates:
        raise SystemExit('Duplicate tool names: ' + ', '.join(duplicates))
    return tools, prompts


def load_descriptions(tools: list[dict], prompts: list[dict]) -> dict:
    data = json.loads(DESCRIPTIONS_FILE.read_text(encoding='utf-8'))
    problems = []
    group_ids = [group['id'] for group in data['groups']]
    for kind, items in (('tools', tools), ('prompts', prompts)):
        described = data[kind]
        names = {item['name'] for item in items}
        for item in items:
            entry = described.get(item['name'])
            if entry is None:
                problems.append(f'{kind}: {item["name"]} has no description in {DESCRIPTIONS_FILE.relative_to(ROOT)}')
            elif kind == 'tools' and entry.get('group') not in group_ids:
                problems.append(f'tools: {item["name"]} has an unknown group {entry.get("group")!r}')
        for name in described:
            if name not in names:
                problems.append(f'{kind}: {name} is described but does not exist in classes/')
    if problems:
        raise SystemExit('\n'.join(problems))
    return data


def catalog_json(tools: list[dict], prompts: list[dict], data: dict, version: str) -> str:
    groups = {group['id']: group for group in data['groups']}
    entries = []
    for tool in ordered(tools, data):
        info = data['tools'][tool['name']]
        entries.append({
            'name': tool['name'],
            'title': tool['title'],
            'description': info['description'],
            'group': info['group'],
            'group_label': groups[info['group']]['label'],
            'rights': tool['rights'],
            'read_only': tool['read_only'],
            'destructive': tool['destructive'],
            'idempotent': tool['idempotent'],
            'dry_run': tool['dry_run'],
            'recorded_in_history': tool['recorded_in_history'],
            'availability': tool['availability'],
        })
    prompt_entries = [{
        'name': prompt['name'],
        'title': prompt['title'],
        'description': data['prompts'][prompt['name']],
        'arguments': prompt['arguments'],
        'rights': prompt['rights'],
        'availability': prompt['availability'],
    } for prompt in sorted(prompts, key=lambda p: p['name'])]
    catalog = {
        'module': 'mintymcpserver',
        'module_version': version,
        'generated_by': 'bin/build-tool-catalog.py',
        'counts': counts(tools),
        'fields': {
            'rights': 'Every right the caller needs (all of them). An empty list: no right of its own.',
            'read_only': 'true: the tool never changes the shop.',
            'destructive': 'true: the tool deletes or overwrites data (MCP destructiveHint).',
            'dry_run': 'true: the tool takes a dry_run argument; run it with dry_run true first.',
            'recorded_in_history': 'true: its writes are recorded and can be undone with change_revert; null: decided by the tool it runs.',
            'availability': 'always, prettyblocks (PrettyBlocks module active), prestashop_9.0_9.1, compact_mode.',
        },
        'tools': entries,
        'prompts': prompt_entries,
    }
    # '</' would close the <script> element early.
    return json.dumps(catalog, ensure_ascii=False, indent=1).replace('</', '<\\/')


def ordered(tools: list[dict], data: dict) -> list[dict]:
    """Tools by domain, then in the order of docs/tool-catalog.json."""
    group_order = {group['id']: index for index, group in enumerate(data['groups'])}
    position = {name: index for index, name in enumerate(data['tools'])}
    return sorted(tools, key=lambda t: (group_order[data['tools'][t['name']]['group']], position[t['name']]))


def counts(tools: list[dict]) -> dict[str, int]:
    regular = [t for t in tools if t['availability'] != 'compact_mode']
    return {
        'total_regular': len(regular),
        'always': sum(1 for t in regular if t['availability'] == 'always'),
        'prettyblocks': sum(1 for t in regular if t['availability'] == 'prettyblocks'),
        'prestashop_9.0_9.1': sum(1 for t in regular if t['availability'] == 'prestashop_9.0_9.1'),
        'compact_mode': sum(1 for t in tools if t['availability'] == 'compact_mode'),
        'read_only': sum(1 for t in regular if t['read_only']),
        'write': sum(1 for t in regular if not t['read_only']),
        'dry_run': sum(1 for t in regular if t['dry_run']),
        'recorded_in_history': sum(1 for t in regular if t['recorded_in_history']),
    }


def esc(text: str) -> str:
    return html.escape(text, quote=False)


def codify(text: str) -> str:
    """Escapes a sentence and puts the identifiers it names (snake_case or dotted) in <code>."""
    return re.sub(r'(?<![\w/.@*])([a-z][a-z0-9]*(?:[_.][a-z0-9]+)+)(?![\w/@*])', r'<code>\1</code>', esc(text))


def yes_no(value: bool | None, none_text: str = 'depends on the tool it runs') -> str:
    if value is None:
        return none_text
    return 'yes' if value else 'no'


def reference_html(tools: list[dict], data: dict) -> str:
    by_group: dict[str, list[dict]] = {}
    for tool in ordered(tools, data):
        by_group.setdefault(data['tools'][tool['name']]['group'], []).append(tool)
    out = []
    for group in data['groups']:
        items = by_group.get(group['id'], [])
        if not items:
            continue
        gid = 'tools-' + group['id']
        out.append(f'<section id="{gid}" aria-labelledby="{gid}-title">')
        out.append(f'<h3 id="{gid}-title">{esc(group["label"])} ({len(items)})</h3>')
        if group.get('intro'):
            out.append(f'<p>{codify(group["intro"])}</p>')
        out.append('<div class="table-wrap"><table class="tools">')
        out.append(f'<caption>Tools of the "{esc(group["label"])}" domain</caption>')
        out.append('<thead><tr><th scope="col">Tool</th><th scope="col">What it does</th><th scope="col">Required rights</th>'
                   '<th scope="col">Type</th><th scope="col"><code>dry_run</code></th><th scope="col">History</th></tr></thead><tbody>')
        for tool in items:
            kind = 'read' if tool['read_only'] else ('write, destructive' if tool['destructive'] else 'write')
            rights = ', '.join(f'<code>{esc(r)}</code>' for r in tool['rights']) or 'no right of its own'
            description = codify(data['tools'][tool['name']]['description'])
            if tool['availability'] != 'always' and group['id'] not in ('prettyblocks', 'compact'):
                description += f' <em>({AVAILABILITY_LABELS[tool["availability"]]})</em>'
            history = 'not applicable' if tool['read_only'] else yes_no(tool['recorded_in_history'])
            out.append(f'<tr id="tool-{tool["name"]}"><th scope="row"><code>{tool["name"]}</code></th><td>{description}</td>'
                       f'<td>{rights}</td><td>{kind}</td><td>{yes_no(tool["dry_run"])}</td><td>{history}</td></tr>')
        out.append('</tbody></table></div>')
        out.append('</section>')
    return '\n'.join(out)


def prompts_html(prompts: list[dict], data: dict) -> str:
    out = ['<div class="table-wrap"><table class="prompts">', '<caption>MCP prompts offered by the module</caption>',
           '<thead><tr><th scope="col">Prompt</th><th scope="col">What it does</th><th scope="col">Arguments</th>'
           '<th scope="col">Required rights</th><th scope="col">Available</th></tr></thead><tbody>']
    for prompt in sorted(prompts, key=lambda p: p['name']):
        arguments = ', '.join(f'<code>{a["name"]}</code>' + (' (required)' if a['required'] else '') for a in prompt['arguments']) or 'none'
        rights = ', '.join(f'<code>{esc(r)}</code>' for r in prompt['rights'])
        out.append(f'<tr id="prompt-{prompt["name"]}"><th scope="row"><code>{prompt["name"]}</code></th>'
                   f'<td>{codify(data["prompts"][prompt["name"]])}</td><td>{arguments}</td><td>{rights}</td>'
                   f'<td>{AVAILABILITY_LABELS[prompt["availability"]]}</td></tr>')
    out.append('</tbody></table></div>')
    return '\n'.join(out)


def rights_html() -> str:
    """Table of the built-in rights, with their back-office labels as written in the code (English source strings)."""
    group_labels = dict(re.findall(r"'([a-z_]+)' => \$this->trans\('([^']+)'", re.search(
        r'function groupLabels\(\).*?\n    \}', ADMIN_CONTROLLER.read_text(encoding='utf-8'), re.S).group(0)))
    permission_labels = {'read': 'read', 'create': 'create', 'update': 'update', 'delete': 'delete'}
    # Initials of the preset labels: Look only, Manage the catalog..., Everything I am allowed to do.
    preset_letters = {'read': 'L', 'catalog': 'M', 'full': 'E'}
    out = ['<div class="table-wrap"><table class="rights">',
           f'<caption>The {len(capabilities())} built-in rights, in the order of the code (classes/Security/Capability.php)</caption>',
           '<thead><tr><th scope="col">Right</th><th scope="col">Back-office label</th><th scope="col">Group</th>'
           '<th scope="col">Required PrestaShop tab</th><th scope="col">Permission</th><th scope="col">Sensitive</th>'
           '<th scope="col">Presets</th></tr></thead><tbody>']
    for cap in capabilities().values():
        label = cap['label']
        group = group_labels.get(cap['group'], cap['group'])
        out.append(f'<tr id="right-{cap["value"].replace(".", "-")}"><th scope="row"><code>{cap["value"]}</code></th><td>{esc(label)}</td>'
                   f'<td>{esc(group)}</td><td><code>{cap["tab"]}</code></td><td>{permission_labels[cap["permission"]]}</td>'
                   f'<td>{"yes" if cap["sensitive"] else "no"}</td><td>{" ".join(preset_letters[p] for p in cap["presets"])}</td></tr>')
    out.append('</tbody></table></div>')
    return '\n'.join(out)


def json_ld(c: dict[str, int], version: str) -> str:
    """schema.org description of the module and of this page."""
    data = {
        '@context': 'https://schema.org',
        '@graph': [
            {
                '@type': 'SoftwareApplication',
                '@id': '#module',
                'name': 'Minty MCP Server',
                'alternateName': 'mintymcpserver',
                'softwareVersion': version,
                'applicationCategory': 'BusinessApplication',
                'applicationSubCategory': 'PrestaShop module',
                'operatingSystem': 'PrestaShop 8.1 to 9.2, PHP 8.1+',
                'author': {'@type': 'Organization', 'name': 'Mintfull Agency', 'url': 'https://mintfull.agency'},
                'description': ('PrestaShop 8.1+ and 9 module that runs an MCP server inside the shop, so that Claude (claude.ai, Claude Desktop, '
                                'Claude Code) can read and change the shop. Login with OAuth 2.1 or personal access keys; rights bounded '
                                'by the PrestaShop profile of the employee; audit log; change history with undo; extension hooks for other modules.'),
                'featureList': [
                    f'{c["total_regular"]} MCP tools, plus {c["compact_mode"]} compact mode tools',
                    'OAuth 2.1 with PKCE, dynamic client registration, optional e-mail code',
                    'Effective rights = module settings ∩ token rights ∩ PrestaShop employee profile',
                    'Audit log of every tool call',
                    'Change history (3 versions per object, 30 days) with undo (change_revert)',
                    'Extension hooks actionMintyMcpServerRegisterRights and actionMintyMcpServerRegisterTools',
                ],
            },
            {
                '@type': 'TechArticle',
                '@id': '#documentation',
                'headline': 'Minty MCP Server documentation',
                'inLanguage': 'en',
                'about': {'@id': '#module'},
                'author': {'@type': 'Organization', 'name': 'Mintfull Agency'},
                'version': version,
            },
        ],
    }
    return ('<script type="application/ld+json">\n' + json.dumps(data, ensure_ascii=False, indent=1).replace('</', '<\\/')
            + '\n</script>')


def counts_html(c: dict[str, int], prompt_count: int) -> str:
    return (f'<p class="counts">The module declares <strong>{c["total_regular"]} tools</strong>: '
            f'{c["always"]} always offered, {c["prettyblocks"]} only if the PrettyBlocks module is active, '
            f'{c["prestashop_9.0_9.1"]} only on PrestaShop 8.1 to 9.1. On top of them come the {c["compact_mode"]} compact mode tools. '
            f'{c["read_only"]} tools read, {c["write"]} write; {c["dry_run"]} accept <code>dry_run</code>; '
            f'the writes of {c["recorded_in_history"]} tools are recorded in the history. '
            f'The module also offers {prompt_count} prompts. '
            f'A connection only sees the tools its rights allow.</p>')


def counts_markdown(c: dict[str, int], prompt_count: int) -> str:
    on_92 = c['always'] + c['prettyblocks']
    return (f'{c["total_regular"]} MCP tools declared ({c["always"]} always offered, {c["prettyblocks"]} with PrettyBlocks, '
            f'{c["prestashop_9.0_9.1"]} on PrestaShop 8.1 to 9.1 only, so {on_92} on a PrestaShop 9.2 shop with PrettyBlocks), '
            f'plus {c["compact_mode"]} compact mode tools and {prompt_count} prompts. '
            f'{c["read_only"]} read, {c["write"]} write, {c["dry_run"]} accept `dry_run`, '
            f'{c["recorded_in_history"]} record their writes in the history.')


def replace_between(text: str, marker: str, content: str, path: Path) -> str:
    pattern = re.compile(r'(<!-- ' + re.escape(marker) + r':start -->)(.*?)(<!-- ' + re.escape(marker) + r':end -->)', re.S)
    if not pattern.search(text):
        raise SystemExit(f'{path.relative_to(ROOT)}: marker {marker} not found')
    return pattern.sub(lambda m: m.group(1) + '\n' + content + '\n' + m.group(3), text, count=1)


def module_version() -> str:
    match = re.search(r"\$this->version\s*=\s*'([^']+)'", (ROOT / 'mintymcpserver.php').read_text(encoding='utf-8'))
    return match.group(1) if match else 'unknown'


def main() -> int:
    check = '--check' in sys.argv
    tools, prompts = parse_sources()
    data = load_descriptions(tools, prompts)
    c = counts(tools)
    version = module_version()

    page = HTML_FILE.read_text(encoding='utf-8')
    page_new = replace_between(page, 'tool-catalog', '<script type="application/json" id="mcp-tool-catalog">\n'
                               + catalog_json(tools, prompts, data, version) + '\n</script>', HTML_FILE)
    page_new = replace_between(page_new, 'tool-reference', reference_html(tools, data), HTML_FILE)
    page_new = replace_between(page_new, 'prompt-reference', prompts_html(prompts, data), HTML_FILE)
    page_new = replace_between(page_new, 'tool-counts', counts_html(c, len(prompts)), HTML_FILE)
    page_new = replace_between(page_new, 'rights-reference', rights_html(), HTML_FILE)
    page_new = replace_between(page_new, 'json-ld', json_ld(c, version), HTML_FILE)

    readme = README_FILE.read_text(encoding='utf-8')
    readme_new = replace_between(readme, 'tool-counts', counts_markdown(c, len(prompts)), README_FILE)

    stale = [path for path, old, new in ((HTML_FILE, page, page_new), (README_FILE, readme, readme_new)) if old != new]
    if check:
        for path in stale:
            print(f'{path.relative_to(ROOT)} is not up to date: run python3 bin/build-tool-catalog.py', file=sys.stderr)
        return 1 if stale else 0
    HTML_FILE.write_text(page_new, encoding='utf-8')
    README_FILE.write_text(readme_new, encoding='utf-8')
    print(f'{c["total_regular"]} tools (+{c["compact_mode"]} compact), {len(prompts)} prompts; updated: '
          + (', '.join(str(p.relative_to(ROOT)) for p in stale) or 'nothing'))
    return 0


if __name__ == '__main__':
    sys.exit(main())
