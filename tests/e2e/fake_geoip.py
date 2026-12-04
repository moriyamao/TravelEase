# Fake ipapi.co for tests: /<ip>/json/ answers for 8.8.8.8, errors otherwise.
import http.server, json, re
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        m = re.match(r'^/([0-9a-fA-F:.]+)/json/$', self.path)
        if m and m.group(1) == '8.8.8.8':
            body = {'ip': '8.8.8.8', 'city': 'Mountain View', 'region': 'California', 'country_name': 'United States', 'country_code': 'US'}
        else:
            body = {'error': True, 'reason': 'Reserved IP Address'}
        data = json.dumps(body).encode()
        self.send_response(200); self.send_header('content-type', 'application/json'); self.send_header('content-length', str(len(data))); self.end_headers(); self.wfile.write(data)
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', 8097), H).serve_forever()
