"""CI smoke test of the MCP endpoint of a shop (standard library only).

  python3 -I smoke.py <base url> <access key> <expected tool count>

Fails when the tool list does not have the expected size, when a call does not answer JSON-RPC,
or when a tool reports an unexpected error (an exception inside PrestaShop or the module). Refusals
of the generated arguments ("does not exist", "nothing to update"...) are expected and pass.
"""
import json, sys, urllib.request, urllib.error

BASE, KEY, EXPECTED = sys.argv[1].rstrip('/'), sys.argv[2], int(sys.argv[3])
failures = []


def call(method, params, fail=True):
    req = urllib.request.Request(
        BASE + '/module/mintymcpserver/mcp',
        data=json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params}).encode(),
        headers={'Authorization': 'Bearer ' + KEY, 'Content-Type': 'application/json',
                 'Accept': 'application/json, text/event-stream', 'MCP-Protocol-Version': '2025-06-18'})
    try:
        body = urllib.request.urlopen(req, timeout=120).read().decode()
    except urllib.error.HTTPError as e:
        body = e.read().decode()
    try:
        data = json.loads(body)
    except ValueError:
        failures.append(f'{method} {json.dumps(params)[:120]}: not JSON: {body[:300]!r}')
        return None
    if 'error' in data:
        failures.append(f'{method} {json.dumps(params)[:120]}: {data["error"]}')
        return None
    result = data['result']
    text = ' '.join(c.get('text', '') for c in result.get('content', []))
    if result.get('isError') and 'unexpected error' in text and fail:
        failures.append(f'{params.get("name")}: {text[:300]}')
    return result, text


def sample(name, schema):
    kind = schema.get('type')
    if isinstance(kind, list):
        kind = [k for k in kind if k != 'null'][0]
    if 'enum' in schema:
        return schema['enum'][0]
    if 'default' in schema:
        return schema['default']
    if kind == 'integer':
        return max(1, schema.get('minimum', 1))
    if kind == 'number':
        return 1
    if kind == 'boolean':
        return name == 'dry_run'
    if kind == 'array':
        return [sample(name, schema.get('items', {}))] if schema.get('minItems', 0) else []
    if kind == 'object':
        return {k: sample(k, v) for k, v in schema.get('properties', {}).items() if k in schema.get('required', [])}
    return 'http://localhost/' if 'url' in name else 'test'


listed = call('tools/list', {})
tools = listed[0]['tools'] if listed else []
print(f'{len(tools)} tools')
if len(tools) != EXPECTED:
    failures.append(f'tools/list: {len(tools)} tools, {EXPECTED} expected')

# Every read-only tool, with generated arguments.
for tool in tools:
    if not tool.get('annotations', {}).get('readOnlyHint'):
        continue
    schema = tool['inputSchema']
    args = {k: sample(k, v) for k, v in schema.get('properties', {}).items() if k in schema.get('required', [])}
    call('tools/call', {'name': tool['name'], 'arguments': args})


def run(name, args):
    answer = call('tools/call', {'name': name, 'arguments': args}, fail=False)
    if answer and answer[0].get('isError'):
        failures.append(f'{name}: {answer[1][:300]}')
    if not answer or answer[0].get('isError'):
        return {}
    structured = answer[0].get('structuredContent')
    if isinstance(structured, dict):
        return structured
    try:
        return json.loads(answer[0]['content'][0]['text'])
    except (KeyError, IndexError, ValueError):
        return {}


# Writes that go through the core order commands and the PrestaShop-version differences.
order = run('order_create', {'id_customer': 2, 'products': [{'id_product': 6, 'quantity': 2}],
                             'payment_module': 'ps_wirepayment', 'id_order_state': 10,
                             'id_address_delivery': 2, 'id_address_invoice': 2, 'id_carrier': 2})
id_order = order.get('id_order')
if id_order:
    detail = (run('order_get', {'id_order': id_order}).get('lines') or [{}])[0].get('id_order_detail')
    run('order_add_product', {'id_order': id_order, 'id_product': 8, 'quantity': 1, 'unit_price_tax_incl': 11.9})
    run('order_add_payment', {'id_order': id_order, 'amount': 1.5, 'payment_method': 'Bank wire'})
    run('order_add_discount', {'id_order': id_order, 'name': 'ci', 'type': 'percent', 'value': '10'})
    run('order_update', {'id_order': id_order, 'tracking_number': 'CI1', 'internal_note': 'ci'})
    if detail:
        run('order_cancel_products', {'id_order': id_order, 'lines': [{'id_order_detail': detail, 'quantity': 1}], 'dry_run': False})
        run('order_refund_partial', {'id_order': id_order, 'lines': [{'id_order_detail': detail, 'quantity': 1, 'amount': 1}], 'dry_run': True})
run('feature_value_create', {'feature_id': 1, 'value': 'ci'})
run('attribute_value_create', {'attribute_group_id': 1, 'name': 'ci'})

if failures:
    print(f'{len(failures)} failure(s):')
    print('\n'.join('- ' + f for f in failures))
    sys.exit(1)
print('MCP smoke test passed')
