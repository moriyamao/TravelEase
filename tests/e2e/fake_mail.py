import http.server, json, sys
LOG = sys.argv[1]
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('content-length', 0)))
        with open(LOG, 'a') as f:
            f.write(body.decode() + "\n")
        self.send_response(201); self.send_header('content-type', 'application/json'); self.end_headers()
        self.wfile.write(b'{"messageId":"x"}')
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', 8099), H).serve_forever()
