import json
import os
import re
import urllib.request
from pathlib import Path


state = Path('.production')


def result(step):
    path = state / f'{step}.result'
    return path.read_text().strip() if path.exists() else 'skipped'


tests, deploy, audit = (result(step) for step in ('test', 'deploy', 'audit'))
version_file = state / 'version'
version = version_file.read_text().strip() if version_file.exists() else ''
success = tests == deploy == audit == 'success'
title = ('Deployment failed' if deploy != 'success' else
         'Deployment succeeded' if success else 'Production dependency audit failed')
payload = {
    'content': f"{os.environ['CI_REPO']} production #{os.environ['CI_PIPELINE_NUMBER']}",
    'allowed_mentions': {'parse': []},
    'embeds': [{
        'url': os.environ['CI_PIPELINE_URL'],
        'title': title,
        'color': 3581518 if success else 16711680,
        'fields': [{'name': name, 'value': value} for name, value in (
            ('Version', version if re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', version) else 'Unresolved'),
            ('Tests', tests), ('Deployment', deploy), ('Production dependency audit', audit),
        )],
    }],
}
try:
    request = urllib.request.Request(os.environ['DISCORD_WEBHOOK_URL'], data=json.dumps(payload).encode(),
                                     headers={'Content-Type': 'application/json', 'User-Agent': 'TechnicSolder-Woodpecker'})
    with urllib.request.urlopen(request, timeout=15) as response:
        print(f'Discord notification delivered ({response.status})')
except (OSError, ValueError, KeyError):
    raise SystemExit('Discord notification failed; check the configured webhook.') from None
