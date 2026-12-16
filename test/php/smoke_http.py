"""Local endpoint smoke test; fake MCP bearer, no VK credentials/network calls."""
import json
import os
import pathlib
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))

def request(base, body=None, bearer=None, session=None):
    headers = {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'}
    if bearer is not None:
        headers['Authorization'] = 'Bearer ' + bearer
    if session:
        headers['Mcp-Session-Id'] = session
        headers['MCP-Protocol-Version'] = '2025-06-18'
    req = urllib.request.Request(base, data=json.dumps(body).encode() if body else None, headers=headers)
    try:
        with opener.open(req, timeout=5) as response:
            return response.status, response.headers, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.headers, error.read().decode()

with tempfile.TemporaryDirectory(prefix='vk-mcp-') as sessions:
    for configured in [None, 'invalid token', 'local-test-only']:
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        env = {'PATH': os.environ['PATH'], 'MCP_SESSION_DIR': sessions, 'MCP_ALLOWED_HOST': '127.0.0.1', 'VK_COMMUNITY_ID': '2'}
        if configured is not None:
            env['MCP_BEARER_TOKEN'] = configured
        process = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', 'public'], cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            base = f'http://127.0.0.1:{port}/mcp.php'
            for _ in range(50):
                try:
                    result = request(base)
                    break
                except (OSError, urllib.error.URLError):
                    if process.poll() is not None:
                        raise RuntimeError('PHP HTTP server could not start')
                    time.sleep(.05)
            else:
                raise RuntimeError('PHP HTTP server did not become ready')
            assert result[0] == 401, (configured, result)
            assert request(base, bearer='wrong')[0] == 401
            if configured != 'local-test-only':
                assert request(base, bearer='local-test-only')[0] == 401
                print('HTTP: absent/invalid configured bearer rejected' if configured else 'HTTP: absent configuration rejected')
                continue
            print('HTTP: missing/wrong request bearer rejected (401)')
            init = {'jsonrpc':'2.0','id':1,'method':'initialize','params':{'protocolVersion':'2025-06-18','capabilities':{},'clientInfo':{'name':'local-smoke','version':'1'}}}
            status, headers, body = request(base, init, 'local-test-only')
            assert status == 200, (status, body)
            session = headers.get('Mcp-Session-Id')
            assert session, 'SDK did not create session'
            status, _, body = request(base, {'jsonrpc':'2.0','method':'notifications/initialized'}, 'local-test-only', session)
            assert status in [200,202,204], (status,body)
            status, _, body = request(base, {'jsonrpc':'2.0','id':2,'method':'tools/list'}, 'local-test-only', session)
            assert status == 200, (status,body)
            if body.lstrip().startswith('data:') or 'event:' in body:
                body = next(line[5:].strip() for line in body.splitlines() if line.startswith('data:'))
            tools = json.loads(body)['result']['tools']
            expected = json.loads((root / 'php/tools.json').read_text())
            expected_names = [t['name'] for t in expected] + ['vk_wall_post', 'vk_wall_post_photo', 'vk_video_save_link', 'vk_story_publish_photo', 'vk_story_publish_video', 'vk_video_upload', 'vk_wall_edit', 'vk_wall_create_comment']
            assert [t['name'] for t in tools] == expected_names
            indexed = {t['name']: t for t in tools}
            assert all(indexed[t['name']]['annotations']['readOnlyHint'] for t in expected)
            assert all(not indexed[name]['annotations']['readOnlyHint'] and not indexed[name]['annotations']['idempotentHint'] for name in ['vk_wall_post', 'vk_wall_post_photo', 'vk_video_save_link', 'vk_story_publish_photo', 'vk_story_publish_video', 'vk_video_upload', 'vk_wall_edit', 'vk_wall_create_comment'])
            print(f'HTTP: initialize + tools/list returned {len(expected)} read tools and four bounded write tools')
            # No VK credentials are configured in this isolated smoke environment.
            # The read tool must report the missing token without making a VK request.
            status, _, body = request(base, {
                'jsonrpc': '2.0', 'id': 3, 'method': 'tools/call',
                'params': {'name': 'vk_wall_get', 'arguments': {'owner_id': -2, 'count': 1}}
            }, 'local-test-only', session)
            assert status == 200, (status, body)
            if body.lstrip().startswith('data:') or 'event:' in body:
                body = next(line[5:].strip() for line in body.splitlines() if line.startswith('data:'))
            tool_result = json.loads(body)['result']
            assert tool_result['isError'] is True, tool_result
            assert tool_result['content'][0]['text'] == 'VK read failed: VK_ID_SERVICE_TOKEN or VK_USER_TOKEN is not configured for wall.get', tool_result
            print('HTTP: missing VK credential produces a safe, distinct read error')

        finally:
            process.terminate()
            process.wait(timeout=5)
