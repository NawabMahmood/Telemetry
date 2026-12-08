# Telemetry and AWS Elemental MediaTailor: connect, publish, and read back

This guide covers the Telemetry desktop app. It describes what Telemetry
actually does today. Where a step has to be done by hand in AWS, it says so.

Commands were written from the script Telemetry generates and from AWS's documented command line.
I could not run them against a real AWS account, so do the first run with `--dry-run` and read the output.

---

## 1. How the connection works

Telemetry never holds your AWS keys. Unless you save a publish endpoint (section 12, optional), it
never talks to AWS itself. Instead:

1. You build the schedule in Telemetry.
2. Telemetry writes a **bash script** of AWS command-line calls for that schedule.
3. You (or a scheduled job) run that script on a computer that is signed in to AWS.
4. The script creates or updates a MediaTailor **channel assembly** channel and prints its playback URL.

So "connecting" means: set up the AWS command line once, fill in the AWS MediaTailor box in Telemetry,
and run the script. "Publishing" means running the script. "Pulling" means reading the playback URL,
channel state and schedule back from AWS with a few commands (section 7). Telemetry does not import
anything from MediaTailor automatically.

### What becomes what

| In Telemetry | In MediaTailor |
|---|---|
| Each server in your stream URLs (for example `https://cdn.example.com`) | A **source location** |
| Each video (the path after the server, for example `/show/index.m3u8`) | A **VOD source**, HLS, in source group `hls` |
| Each scheduled program, promo or B-roll clip | A **program** with an exact start time |
| An ad placed before an item | A pre-roll **ad break** on that item |
| A lone ad that can't be attached to an item | Its own program |
| Off-air time | The **filler slate** |
| The channel | One **LINEAR** channel with one HLS output named `index` |

---

## 2. Before you start

### Your videos

- **HLS only.** Every video that should air must be an HLS playlist (its address contains `.m3u8`).
  Anything else is left out with a warning and the slate plays in its place.
- **MediaTailor must be able to fetch them.** The script creates plain source locations with no access
  settings, so each `.m3u8` and its segments must be reachable over HTTPS without a login. If your
  videos sit in a private S3 bucket or behind a token, add access configuration to the source location
  in the AWS console after the first run (MediaTailor > Source locations > your location > Edit).
- **Encode them alike.** Channel assembly stitches the videos into one stream. AWS expects every source
  in a channel to share the same renditions (resolutions and bitrates), segment length and codecs.
  Mixed encodes are the usual cause of players stalling at program boundaries.
- **Durations must be real.** MediaTailor uses each video's true length. In Telemetry, run
  **Pre-flight** and **Library > Verify all durations** and fix every mismatch before publishing.
- **A filler slate.** One HLS video that plays whenever nothing is scheduled. By default Telemetry uses
  the first HLS item in the channel's B-roll list.

### AWS

- An AWS account with MediaTailor available in the region you choose.
- **AWS CLI version 2** on the computer that will run the script.
- **bash.** Mac and Linux have it. On Windows use Git Bash or WSL (Ubuntu); the script will not run in
  Command Prompt or PowerShell.
- A running channel is billed by AWS for as long as it runs. Check the MediaTailor pricing page for
  your region before starting one, and stop channels you are not using (section 9).

### Desktop app note

The desktop app's links start with `http://127.0.0.1:47600/`. They only work on the same computer and
only while the app is open. So the "Keep MediaTailor up to date" commands (section 6) must run on that
same computer with the app open. If you want a server to keep the channel fed around the clock, download
the script by hand (Export menu) and copy it to the server each time.

If you run a publishing endpoint in your AWS account, the app can send the schedule to it from the
Publish window instead (section 12).

---

## 3. One-time AWS setup

### 3.1 Install and check the AWS CLI

Install version 2 from https://aws.amazon.com/cli/ and check it:

```bash
aws --version
```

### 3.2 Create a limited user for the script

In the AWS console, open IAM and create a user (or role) used only for this. Attach this policy and
nothing else. It covers every call the script makes, plus the few manual commands in this guide.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "TelemetryMediaTailor",
      "Effect": "Allow",
      "Action": [
        "mediatailor:CreateSourceLocation",
        "mediatailor:DescribeSourceLocation",
        "mediatailor:CreateVodSource",
        "mediatailor:DescribeVodSource",
        "mediatailor:CreateChannel",
        "mediatailor:DescribeChannel",
        "mediatailor:StartChannel",
        "mediatailor:StopChannel",
        "mediatailor:CreateProgram",
        "mediatailor:DeleteProgram",
        "mediatailor:GetChannelSchedule",
        "mediatailor:PutChannelPolicy",
        "mediatailor:GetChannelPolicy",
        "mediatailor:ListChannels"
      ],
      "Resource": "*"
    }
  ]
}
```

Do not give this user IAM, S3 or any other service. The scheduled job runs whatever script Telemetry
returns, so the damage it could do is limited to what this user may do.

### 3.3 Sign the computer in

Create an access key for that user, then:

```bash
aws configure
```

Enter the access key, the secret key, your region (for example `us-east-1`) and `json`. Check it:

```bash
aws sts get-caller-identity
```

It should print your account number. If you use named profiles, set `AWS_PROFILE` before running the
script (section 5.4).

---

## 4. Set up the channel in Telemetry

Open **Schedule**, pick the channel, and open the **AWS MediaTailor** box in the right column.

| Setting | What to enter |
|---|---|
| **Channel name** | The name in AWS. Letters, numbers, `-` and `_` only. Defaults to `telemetry-<channel>`. |
| **Region** | The AWS region, for example `us-east-1`. |
| **Tier** | Basic or Standard, as AWS offers them. Basic is the default. |
| **Filler slate** | An HLS address, or leave empty to use the first HLS video in B-roll. |
| **Manifest window** | Seconds of video listed in the live playlist. Default 60. |
| **Program limit** | Most programs sent per run. Default 400, which is AWS's usual per-channel quota. |
| **Schedule ahead** | Hours of programs sent each run. Default 48. |
| **Ad markers** | DATERANGE suits most players. SCTE-35 enhanced writes CUE-OUT / CUE-IN tags. |

Two rules that matter later:

- **Keep the channel name and region the same.** Every run then adds to the same channel and the
  playback URL never changes. Change either and you get a new channel with a new URL.
- **"Don't use MediaTailor for this channel"** in the same box turns the export off for that channel.

Click **Save changes**. The box's status line should read something like "390 programs ready". If it
says "Needs attention", open it: it lists what is wrong (no HLS slate, non-HLS videos, and so on).

Then run **Pre-flight** from the top bar and fix anything it reports.

---

## 5. Publish the first time

### 5.1 Download the script

**Export > MediaTailor setup script.** You get `mediatailor-<channel>.sh`. Put it in a folder of its
own, for example `~/telemetry-<channel>`, and always run it from there. The script keeps a small file
next to itself, `.telemetry-<channel>-programs`, listing the programs it created. If you run it from
somewhere else it loses track of them.

(**Export > MediaTailor plan (JSON)** is the same plan as data, useful for checking or for your own
tooling. You don't need it to publish.)

### 5.2 Dry run

```bash
bash mediatailor-<channel>.sh --dry-run
```

This prints every AWS command and changes nothing. Read it: the source locations should be your video
servers, and the first programs should match your schedule.

### 5.3 Create the channel

```bash
bash mediatailor-<channel>.sh
```

This creates the source locations, the VOD sources, the channel and the programs. Anything that
already exists is reused, so running it again is safe. At the end it prints the **playback URL** and
whether the channel is running.

### 5.4 Options

| Option | Effect |
|---|---|
| `--dry-run` | Print the commands only. |
| `--prune` | Also remove upcoming programs that are no longer in the schedule (section 6.3). |
| `--start` | Start the channel when done. A running channel is billed. |
| `--public` | Let anyone with the playback URL watch (section 5.5). |
| `-h`, `--help` | Show the usage notes. |

To use a different region or profile for one run:

```bash
AWS_PROFILE=telemetry AWS_REGION=us-west-2 bash mediatailor-<channel>.sh --dry-run
```

To keep the tracking file somewhere else, set `TELEMETRY_STATE_DIR` to that folder.

### 5.5 Allow players to read the stream

A new channel has no channel policy, and without one the playback URL answers "403 Forbidden".
Run the script once with `--public`:

```bash
bash mediatailor-<channel>.sh --public
```

This sets a policy that lets anyone with the playback URL fetch the stream, and nothing else. If the
channel already has a policy, the script leaves it as it is. You only need this once per channel.
Every run also tells you if the channel still has no policy.

To restrict who can watch instead, skip `--public` and set your own policy in the console
(MediaTailor > Channels > your channel > Channel policy), usually with a CDN such as CloudFront in
front. For reference, the policy `--public` sets is:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "AllowAnonymous",
      "Effect": "Allow",
      "Principal": "*",
      "Action": "mediatailor:GetManifest",
      "Resource": "arn:aws:mediatailor:REGION:ACCOUNT:channel/CHANNEL-NAME"
    }
  ]
}
```

### 5.6 Start the channel

```bash
aws mediatailor start-channel --region us-east-1 --channel-name telemetry-mychannel
```

Or run the script with `--start` (first time: `--public --start` does both). Then open the playback URL in an HLS player (Safari, VLC, or any
hls.js test page).

### 5.7 Timing rules to expect

- MediaTailor will not accept a program that starts in less than 15 minutes. The script skips those,
  so on the first run the slate plays until the first accepted program begins.
- Programs are placed at exact clock times, so the channel follows the guide Telemetry publishes.

---

## 6. Keep it published

A MediaTailor channel plays each program once. It must be fed new programs regularly or it runs out
and shows the slate.

### 6.1 What each run does

- **Rolling window.** Sends the next *Schedule ahead* hours (48 by default).
- **No duplicates.** Program names are built from the title and start time, so a run only adds what
  is missing.
- **Cleanup.** Removes programs that finished more than an hour ago, keeping you under the quota.
- **No overlap.** If a run is still going when the next starts, the new one skips itself.

### 6.2 Run it automatically

Open **Keep MediaTailor up to date** in the right column. It gives two commands to copy:

- **Run now**: downloads the latest script from Telemetry and runs it with `--prune`.
- **Run every 6 hours**: the same as a crontab line. It writes its output to `mediatailor.log`.

On the computer that is signed in to AWS:

```bash
crontab -e
```

Paste the crontab line and save. If cron reports that `aws` can't be found, put this on the first line
of the crontab:

```bash
PATH=/usr/local/bin:/usr/bin:/bin
```

Keep *Schedule ahead* longer than the gap between runs. With 48 hours ahead and a run every 6 hours,
there are always at least 42 hours queued.

On Windows there is no cron. Use Task Scheduler to run the "Run now" command through Git Bash or WSL
on the same schedule.

### 6.3 When you edit the schedule

Save in Telemetry, then run the script with `--prune` (the copied commands already include it).
`--prune` replaces **upcoming** programs that changed. It never touches:

- what is on air now,
- anything starting within 15 minutes,
- programs Telemetry did not create.

So a change takes effect from the first program that starts more than 15 minutes after the run.
Custom days and weekly layouts are picked up the same way on the next run.

### 6.4 The link is a secret

The link in those commands contains the channel's feed secret. Anyone who has it can download the
schedule and the script (not your AWS keys). It also ends up in the crontab and in web-server logs, so
keep those private. **Create new links** in the same box replaces every link for the channel; after
using it, update the crontab line and any guide apps.

---

## 7. Read back from MediaTailor

Telemetry does not fetch these for you. Run them where the AWS CLI is signed in.

Playback URL:

```bash
aws mediatailor describe-channel --region us-east-1 --channel-name telemetry-mychannel --query "Outputs[0].PlaybackUrl" --output text
```

Is it running:

```bash
aws mediatailor describe-channel --region us-east-1 --channel-name telemetry-mychannel --query "ChannelState" --output text
```

What is queued for the next 24 hours:

```bash
aws mediatailor get-channel-schedule --region us-east-1 --channel-name telemetry-mychannel --duration-minutes 1440 --query "ScheduleEntries[].[ApproximateStartTime,ProgramName,ApproximateDurationSeconds]" --output table
```

All channels in the region:

```bash
aws mediatailor list-channels --region us-east-1 --query "Items[].[ChannelName,ChannelState]" --output table
```

### Put the playback URL back into Telemetry

Open the **Channel** box on the Schedule screen and paste the URL into **Playback URL**, then save.

### Check it from Telemetry's side

The **Health** screen shows, per channel:

- **MediaTailor**: how many programs are ready to send and how far ahead they reach.
- **Scheduled job**: when the script link was last fetched. If this is older than your cron interval,
  the job is not running.

Compare the guide (Guide grid, or the XMLTV feed) with the `get-channel-schedule` output to confirm
the two agree.

---

## 8. Ads

- An ad scheduled before an item is sent as a pre-roll ad break on that item, with your ad video as
  the break's content. Played as is, viewers see your ad.
- The stream carries ad markers (DATERANGE or SCTE-35, per the Ad markers setting). If you put a
  MediaTailor **ad insertion** configuration in front of the channel's playback URL, MediaTailor can
  replace those breaks with ads from an ad server. That configuration is created in AWS, not by
  Telemetry.

---

## 9. Stop, change or remove

Stop the channel (stops the billing for running time):

```bash
aws mediatailor stop-channel --region us-east-1 --channel-name telemetry-mychannel
```

Changing settings: Schedule ahead, program limit and the schedule itself take effect on the next run.
The script reuses an existing channel as it is, so changing tier, slate, manifest window or ad markers
in Telemetry does not alter a channel that already exists. Change those in the AWS console, or delete
the channel and let the script recreate it (the playback URL will change).

Removing everything is done in the AWS console, in this order: stop the channel, delete its programs,
delete the channel, then delete the VOD sources and source locations you no longer need. Also remove
the crontab line and the `.telemetry-<channel>-programs` file.

---

## 10. Troubleshooting

| What you see | Likely cause and fix |
|---|---|
| "The AWS CLI isn't installed" | Install AWS CLI v2; in cron, add the `PATH=` line from section 6.2. |
| "The AWS CLI isn't signed in" | Run `aws configure`, or set `AWS_PROFILE`. Cron runs as a specific user; sign that user in. |
| AccessDenied on a command | The IAM policy in section 3.2 is missing that action. |
| Playback URL returns 403 | No channel policy. Run the script once with `--public` (section 5.5). |
| Playback URL returns 404 or an empty playlist | The channel is not started (section 5.6), or nothing is scheduled yet and the slate can't be fetched. |
| Slate plays instead of a program | The video is not HLS, MediaTailor can't reach it, or it was added less than 15 minutes before its start. |
| Programs drift or cut off early | A video's real length differs from Telemetry's. Run Pre-flight and Verify all durations. |
| Stalls at program boundaries | Sources are encoded differently. Re-encode to one set of renditions and segment length. |
| "Programs skipped" for quota | You are at the per-channel program limit. Lower Schedule ahead, run more often, or ask AWS to raise the quota and raise Program limit to match. |
| Edits don't show up | Run with `--prune`; changes inside the next 15 minutes can't be applied. |
| Old programs never get removed | The script was run from a different folder and lost its tracking file. Run it from the original folder. |
| Health says the script was never fetched | The cron job is not running, or (desktop app) the app was closed or the job is on another computer. |
| Cron line stopped working after "Create new links" | The old link is dead. Copy the new crontab line. |

---

## 11. Quick checklist

1. Videos are HLS, publicly fetchable, encoded alike, durations verified.
2. AWS CLI v2 installed and signed in as a MediaTailor-only user.
3. AWS MediaTailor box filled in; channel saved; Pre-flight clean.
4. Script downloaded into its own folder; `--dry-run` read; then run for real.
5. Script run once with `--public` (section 5.5).
6. Channel started; playback URL plays.
7. Crontab line installed; Health shows the script being fetched.
8. Playback URL pasted into the Channel box.

---

## 12. Publishing to an endpoint (optional)

Sections 3 to 6 publish by running a script with the AWS command line. This section is a second way,
for people who run a **publishing endpoint**: a small web service in their own AWS account that takes a
schedule over HTTPS and keeps the MediaTailor channel fed.

Telemetry does not come with an endpoint, and this guide does not build one. This section says what the
app does, and exactly what an endpoint has to accept and answer. If you have no endpoint, leave the two
settings empty and nothing in Telemetry changes.

### 12.1 Set it up

In **Settings > AWS MediaTailor**:

| Setting | What to enter |
|---|---|
| Channel name in AWS | The MediaTailor channel the endpoint feeds. The endpoint is sent this name with every schedule. |
| Publish endpoint | The endpoint's address. It must start with `https://`. Leave out `/v1/schedule`; Telemetry adds it. |
| Endpoint key | The key the endpoint expects. After saving, the box is empty and says a key is saved. Leave it empty to keep that key. |

Choose **Save channel settings**. To turn it off again, empty the Publish endpoint box and save; the key
is forgotten with it.

### 12.2 Check, then publish

1. On the Schedule screen choose **Publish**. With an endpoint saved, the window has a
   **Send to MediaTailor** part that names the server and the AWS channel.
2. **Check** sends the schedule with a flag that says "test only". The endpoint answers without changing
   anything. Fix what it reports.
3. **Publish** sends the schedule for real.

The **Publish** button is off while the window lists problems to fix first. **Check** always works.

| The window says | What it means |
|---|---|
| The check passed: nothing was changed | The endpoint would accept this schedule. |
| The endpoint accepted the schedule (version N) | Published. The lines under it say how many programs are new, already there, to be removed, or too close to air to change. |
| The endpoint refused the schedule (HTTP 4xx) | Nothing was changed. The endpoint's own reasons are listed. |
| The endpoint refused the key | The key is wrong or was replaced. Paste the current one in Settings. |
| Nothing answers at that address | The address is wrong. |
| The endpoint could not be reached | The address is wrong, or this computer is offline. If this happens on **Publish**, Telemetry cannot know whether the schedule arrived: run **Check** and read the counts. |
| The endpoint had a problem (HTTP 5xx) | The endpoint failed. As above, run **Check** to see what it has. |
| Nothing was sent: the schedule isn't ready for MediaTailor | The plan itself has errors (for example no filler slate, or nothing scheduled). These are the same errors the script would print. |

Telemetry sends **when you press Publish**. It does not publish on a timer. The schedule covers the hours
in **Schedule ahead**, so publish again before they run out, unless your endpoint keeps the channel fed by
itself. Every publish is written to the activity log on the Health screen, with the server and the AWS
channel name.

### 12.3 What Telemetry sends

One request per press of Check or Publish:

```
POST <Publish endpoint>/v1/schedule
x-telemetry-key: <Endpoint key>
content-type: application/json

{
  "plan":        { ... },                # exactly what Export > MediaTailor plan (JSON) gives
  "channel":     "<Channel name in AWS>",
  "dry_run":     true,                   # true for Check, false for Publish
  "block_hours": 4                       # the channel's block length
}
```

The plan lists the programs for the next **Schedule ahead** hours, each with its start time in
milliseconds (`start_ms`), its length, and the video it plays, plus the source locations and VOD sources
they need. Telemetry waits up to 40 seconds for the answer and does not follow redirects.

### 12.4 What the endpoint must answer

JSON, with one of these:

| Status | Body | Meaning |
|---|---|---|
| 200 | `{"ok": true, "dry_run": true, "summary": {...}}` | A check. Nothing was changed. |
| 202 | `{"ok": true, "version": 12, "summary": {...}}` | Accepted. |
| 400, 403, 409, 422 | `{"ok": false, "errors": ["...", "..."]}` | Refused. Nothing was changed. Each error is one plain sentence; Telemetry shows the first 12. |
| 401 or 403 with no `errors` | anything | The key was not accepted. |

Rules the app relies on:

- **A refusal changes nothing.** Check the whole schedule first, then apply all of it or none of it.
- **A check changes nothing**, and its answer carries `"dry_run": true`. If a check is answered without
  that flag, Telemetry warns that the schedule may have been published.
- **Publishing the same schedule twice is harmless.** People press the button again after a timeout.

`summary` is optional. Telemetry turns these fields into plain lines when they are present, and ignores
anything else:

| Field | Shown as |
|---|---|
| `will_create`, `unchanged`, `will_remove` | "Programs: 90 new, 4 already there, 2 to remove." |
| `frozen` | "2 programs start too soon to change and were left as they are." |
| `truncated`: `{"kept", "dropped", "kept_until"}` | "Only the first 380 programs fit the channel's limit. The 25 after ... were left out; publish again later to send them." |
| `plan_warnings`: list of sentences | "Note: ..." (the first three) |
| `warnings`: a number | "3 warnings from the endpoint about single programs." |

If the answer also has `"rows": [{"warnings": ["..."]}, ...]`, Telemetry groups those warnings and shows
the three most common with a count, instead of the bare number.

### 12.5 The key

- It is kept on this computer with Telemetry's other settings. It is **not encrypted**, so anyone who can
  read Telemetry's data folder can read it. Use a key made only for this endpoint, and replace it if the
  computer is lost.
- It is sent only in the `x-telemetry-key` header, only to the address you saved, and only over HTTPS.
  (Plain `http://` is accepted for `127.0.0.1` and `localhost` only, for testing an endpoint on the same
  computer.)
- It is never written into the plan, the script, a channel backup or the activity log, and no screen
  shows it again after it is saved.
- Change the address to a different server without typing a key, and the saved key is forgotten.
- Deleting the channel forgets its address and key.

### 12.6 What it does not do

- It does not create the MediaTailor channel, start it, or set its access policy. The endpoint, the
  script, or you in the AWS console do that.
- It does not read anything back from AWS. Section 7 still applies.
- It does not replace the script, which works as before. Use one of the two for a given channel, not
  both: the script keeps its own record of the programs it sent and knows nothing of programs an
  endpoint added.
