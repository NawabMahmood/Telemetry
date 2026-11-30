#!/usr/bin/env python3
"""Stand-in for the AWS CLI used by tests/mediatailor-test.php.

Logs every call as a JSON line to $FAKE_AWS_LOG, checks that every JSON
argument parses, and answers like MediaTailor would:
  FAKE_AWS_MODE=fresh     nothing exists yet
  FAKE_AWS_MODE=existing  everything exists; $FAKE_AWS_PROGRAMS lists scheduled programs
"""
import json, os, sys

JSON_ARGS = {'--http-configuration', '--http-package-configurations', '--filler-slate', '--outputs', '--schedule-configuration', '--ad-breaks', '--policy'}
args = sys.argv[1:]
mode = os.environ.get('FAKE_AWS_MODE', 'fresh')

entry = {'args': args, 'json': {}}
for i, a in enumerate(args):
    if a in JSON_ARGS:
        try:
            entry['json'][a] = json.loads(args[i + 1])
        except Exception as e:  # noqa
            print(f'Invalid JSON for {a}: {args[i + 1]!r} ({e})', file=sys.stderr)
            sys.exit(254)
with open(os.environ['FAKE_AWS_LOG'], 'a') as f:
    f.write(json.dumps(entry) + '\n')

if args[:1] == ['sts']:
    print('{"Account":"123456789012"}'); sys.exit(0)
# drop "mediatailor --region X"
if args[:1] != ['mediatailor']:
    sys.exit(2)
rest = args[1:]
if rest[:1] == ['--region']:
    rest = rest[2:]
cmd = rest[0]

if cmd.startswith('describe-'):
    if mode == 'existing' or cmd == 'describe-channel' and '--query' in rest:
        q = rest[rest.index('--query') + 1] if '--query' in rest else ''
        if 'PlaybackUrl' in q: print('https://abc.channel-assembly.mediatailor.us-east-1.amazonaws.com/v1/channel/demo/index.m3u8')
        elif 'ChannelState' in q: print('STOPPED')
        elif q == 'Arn': print('arn:aws:mediatailor:us-east-1:123456789012:channel/demo')
        else: print('{}')
        sys.exit(0)
    print(f'An error occurred (NotFoundException) when calling the {cmd} operation', file=sys.stderr); sys.exit(254)
if cmd == 'get-channel-policy':
    if os.environ.get('FAKE_AWS_POLICY'):
        print(os.environ['FAKE_AWS_POLICY']); sys.exit(0)
    print('An error occurred (NotFoundException) when calling the GetChannelPolicy operation', file=sys.stderr); sys.exit(254)
if cmd == 'put-channel-policy':
    print('{}'); sys.exit(0)
if cmd == 'get-channel-schedule':
    if mode == 'existing':
        print('\t'.join(os.environ.get('FAKE_AWS_PROGRAMS', '').split(',')))
        sys.exit(0)
    print('An error occurred (NotFoundException)', file=sys.stderr); sys.exit(254)
if cmd == 'create-program' and mode == 'existing' and os.environ.get('FAKE_AWS_CONFLICT') and os.environ['FAKE_AWS_CONFLICT'] in rest:
    print('An error occurred (ConflictException) when calling the CreateProgram operation: already exists', file=sys.stderr); sys.exit(254)
if cmd.startswith(('create-', 'delete-', 'start-')):
    print('{}'); sys.exit(0)
print(f'unexpected command {cmd}', file=sys.stderr); sys.exit(2)
