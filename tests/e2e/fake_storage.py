import http.server, json, os, re
KEYS = os.environ.get('E2E_STORAGE_KEYS', 'storage_keys.txt')
store = {}
class H(http.server.BaseHTTPRequestHandler):
    def send(self, code, body=b'', ctype='application/json'):
        self.send_response(code); self.send_header('content-type', ctype); self.send_header('content-length', str(len(body))); self.end_headers(); self.wfile.write(body)
    def do_GET(self):
        if re.match(r'^/storage/v1/bucket/[\w-]+$', self.path): return self.send(200, b'{"public":false}')
        m = re.match(r'^/storage/v1/object/authenticated/[\w-]+/([a-f0-9]{64})$', self.path)
        if m and m.group(1) in store: return self.send(200, store[m.group(1)], 'application/octet-stream')
        self.send(404, b'{}')
    def do_POST(self):
        m = re.match(r'^/storage/v1/object/[\w-]+/([a-f0-9]{64})$', self.path)
        body = self.rfile.read(int(self.headers.get('content-length', 0)))
        if m: store[m.group(1)] = body; return self.send(200, b'{}')
        self.send(400, b'{}')
    def do_DELETE(self):
        body = json.loads(self.rfile.read(int(self.headers.get('content-length', 0))) or b'{}')
        for k in body.get('prefixes', []): store.pop(k, None)
        open(KEYS, 'w').write("\n".join(store))
        self.send(200, b'[]')
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', 8098), H).serve_forever()
