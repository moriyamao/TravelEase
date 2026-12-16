# Local stand-in for the Groq chat completions API (tests only; never contacted in production).
# Trip ideas: four activities on the first trip day, one of them expensive, and a
# realism check that says "not realistic" when the budget is under 1,000 per
# traveler per day. Support chat: "refund" escalates, anything else gets an answer.
import http.server, json, sys

class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers.get('content-length', 0))) or b'{}')
        fmt = (body.get('response_format') or {}).get('json_schema', {}).get('name')
        msgs = body.get('messages', [])
        user = msgs[-1]['content'] if msgs else ''
        if fmt == 'trip_activity_ideas':
            d = json.loads(user)
            s = d['start_date']
            budget = d.get('total_budget') or 0
            people = d.get('travelers') or d.get('guests') or 1
            realistic = budget >= 1000 * d['days'] * people
            content = json.dumps({
                'feasibility': {'realistic': realistic,
                                'summary': ('The budget covers food, transport and these activities.' if realistic
                                            else 'The budget is too small for lodging and food for this group.'),
                                'suggested_days': d['days'] if realistic else max(1, d['days'] - 1),
                                'minimum_budget': 1000 * d['days'] * people},
                'ideas': [
                    {'title': 'Sunrise at the boardwalk', 'location': 'Cloud 9, General Luna', 'item_date': s, 'start_time': '05:30', 'end_time': '07:00', 'estimated_cost': 0, 'notes': 'Free and quiet at dawn.'},
                    {'title': 'Lagoon paddle', 'location': 'Sugba Lagoon', 'item_date': s, 'start_time': '09:00', 'end_time': '12:00', 'estimated_cost': 60, 'notes': 'Calm turquoise water.', 'about': 'A hidden saltwater lagoon reached by boat, ringed by mangroves and limestone. Most visits take about three hours.', 'tip': 'Go early before the tour boats arrive.'},
                    {'title': 'Private island charter', 'location': 'Naked Island', 'item_date': s, 'start_time': '13:00', 'end_time': '17:00', 'estimated_cost': 999999, 'notes': 'Far over any small budget.'},
                    {'title': 'Rock pools', 'location': 'Magpupungko', 'item_date': s, 'start_time': '14:00', 'end_time': '15:30', 'estimated_cost': 40, 'notes': 'Best at low tide.'},
                ]})
            if d.get('plan_type') == 'event' and 'realistic events' in msgs[0]['content']:
                c = json.loads(content)
                c['ideas'] = [
                    {'title': 'Guest arrival and registration', 'location': d.get('venue', ''), 'item_date': s, 'start_time': '17:00', 'end_time': '17:30', 'estimated_cost': 0, 'notes': 'Set up a welcome table.'},
                    {'title': 'Dinner buffet', 'location': d.get('venue', ''), 'item_date': s, 'start_time': '18:00', 'end_time': '19:30', 'estimated_cost': 500, 'notes': 'Order for the confirmed count.'},
                ]
                content = json.dumps(c)
        elif fmt == 'trip_plan_review':
            content = json.dumps({'budget': [{'text': 'Your planned costs fit the budget.'}], 'ideas': [{'text': 'Add a rest afternoon.'}], 'schedule': []})
        else:
            content = ('[ESCALATE] I will connect you with our support team.' if 'refund' in str(user).lower()
                       else 'To invite someone, open your trip and use Invite a traveler in the Members section.')
        out = json.dumps({'choices': [{'message': {'content': content}, 'finish_reason': 'stop'}]}).encode()
        self.send_response(200); self.send_header('content-type', 'application/json'); self.send_header('content-length', str(len(out))); self.end_headers(); self.wfile.write(out)

http.server.ThreadingHTTPServer(('127.0.0.1', int(sys.argv[1]) if len(sys.argv) > 1 else 8096), H).serve_forever()
