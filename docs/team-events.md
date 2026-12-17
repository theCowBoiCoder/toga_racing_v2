# Team events and driver availability

Managers draft a race with one or more possible dates, publish it to Discord as a poll, and see who can race. Drivers answer in Discord or on the website; both show the same answers.

Everything is off until it is switched on, and posting to Discord has its own switch.

## Settings

Lists are comma separated `id:label` pairs. The label is what managers see in menus. Put quotes around a value that contains spaces.

**Giving a simulator its own drivers and channel:** use its exact name as the label. Every event for that simulator then goes to that channel and that role, and managers cannot pick another.

```env
DISCORD_DRIVER_ROLE_IDS="123:iRacing,456:Le Mans Ultimate"
DISCORD_EVENT_CHANNEL_IDS="789:iRacing,012:Le Mans Ultimate"
```

For a simulator with no matching label, the manager chooses both.

| Variable | Purpose |
| --- | --- |
| `TEAM_EVENTS_ENABLED` | Turns on the team pages, commands and poll controls. Default `false`. |
| `TEAM_EVENTS_PUBLISHING_ENABLED` | Allows anything to be posted to Discord: polls, updates, reminders. Default `false`. |
| `DISCORD_GUILD_ID` | The team's Discord server. |
| `DISCORD_EVENT_MANAGER_ROLE_IDS` | Roles that can manage events. Server administrators are not included automatically. |
| `DISCORD_DRIVER_ROLE_IDS` | Roles that can respond, for example `"123:Esports, 456:Academy"`. |
| `DISCORD_EVENT_CHANNEL_IDS` | Channels a poll may be posted to. Slash commands default to the first one that does not belong to a simulator. |
| `TEAM_EVENTS_REMINDER_HOURS` | Hours before a deadline to remind drivers automatically. `0` turns this off. |
| `TEAM_EVENTS_REMIND_PARTIAL` | Also remind drivers who answered only some dates. Default `true`. |
| `TEAM_EVENTS_THREADS_ENABLED` | Lets managers open a private thread for a confirmed line-up. Default `false`. |
| `DISCORD_EVENT_THREAD_CHANNEL_ID` | Channel for those threads. Defaults to the channel the poll was posted in. |
| `TEAM_EVENTS_RETENTION_DAYS` | Permanently deletes an event and everything recorded about it this many days after its last date. `0` keeps everything. |
| `TEAM_EVENTS_QUEUE_CONNECTION` | Queue connection for Discord work. Default `database`. |

It also uses the existing `DISCORD_BOT_TOKEN`, `DISCORD_PUBLIC_KEY`, `DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET` and `DISCORD_REDIRECT_URI`. `APP_URL` must be the public address, because Discord messages link to it. If any role, server or enable setting is missing, nobody has access.

Run `php artisan config:cache` after changing settings if configuration is cached.

## Discord setup

1. In the Developer Portal, turn on the bot's **Server Members Intent**. Without it, managers cannot see who has not answered and reminders are not sent.
2. Give the bot View Channel, Send Messages and Embed Links in each poll channel. To notify drivers when a poll is posted, make the driver roles mentionable or give the bot permission to mention all roles.
3. For discussion threads, also give it Create Private Threads, Send Messages in Threads and Manage Threads. Drivers need View Channel on that channel.
4. Keep the existing Interactions Endpoint URL (`/discord/interactions`) and OAuth redirect URL. Neither changes.
5. Run `php artisan race-events:register-command`. It is safe to repeat, and needs repeating when roles, channels or simulators change. Add `--show` to see what would be sent.

Anyone can see `/race-event` in Discord, but only managers can use it. To hide it, restrict it under Server Settings → Integrations.

## Processes that must be running

| Process | Command |
| --- | --- |
| Queue worker | `php artisan queue:work database --queue=emails,discord --sleep=1 --tries=3 --timeout=30` |
| Scheduler | `php artisan schedule:run` every minute from cron, or `php artisan schedule:work` |

**The current worker listens only to `emails`.** Until `discord` is added, polls stay on "Publishing". `compose.yaml` includes both processes for local use.

The scheduler closes polls at their deadline, sends automatic reminders, catches up missed message updates and archives threads a day after each race. If it stops, late votes are still refused, because the deadline is checked on every vote.

## When something goes wrong

| What you see | What it means | What to do |
| --- | --- | --- |
| "The last attempt did not post" | Discord refused the message. Nothing was posted. | Fix the cause shown, then publish again. |
| "Check Discord before continuing" | Discord's reply was lost, so the poll may or may not be there. | Look in the channel. Paste the message link if it is there; otherwise choose "It was not posted". |
| "Discord is out of date" | The poll exists but could not be updated. | Fix the cause, then choose "Try again". |
| "Messages that did not arrive" | A driver could not be reached. | Contact them directly. |
| "Team list unavailable" | The bot could not read the member list. | Check the Server Members Intent. |

Failures are also written to the application log with the event or notice ID.

## Participation records

The participation page keeps three facts apart: what a driver answered, whether a manager selected them, and whether they raced. Attendance stays "Not recorded" until a manager enters it. Who could have answered is recorded when each poll closes, because roles change later.

Only managers can see or export it. The CSV leaves out Discord IDs and override reasons, and each export is logged.

## Turning it off

Set `TEAM_EVENTS_PUBLISHING_ENABLED=false` to stop all posting but keep the pages, or `TEAM_EVENTS_ENABLED=false` to switch the whole feature off. Saved data is kept and existing features are unaffected. Polls already in Discord stay visible, but their controls reply that they are unavailable.

Prefer switching off to rolling back. Rolling back the `2026_12_17_*` migrations permanently deletes every event and answer.

## Pilot checklist

Not yet done. Each step needs the team's approval before it is run against the live server.

- [ ] Database backed up, then migrations run
- [ ] Private test server and channel configured, with test manager and driver roles
- [ ] Worker listens to `discord`; scheduler running
- [ ] Draft created on the website and by slash command, with publishing still off
- [ ] Publishing on: poll posted, dates correct for drivers in two timezones
- [ ] A driver answers in Discord, changes the answer on the website, and the totals update
- [ ] Someone without a role is refused in both places
- [ ] A date is moved, and only affected drivers are asked again
- [ ] A reminder arrives privately; a second is not sent within the hour
- [ ] The deadline passes and the poll closes by itself
- [ ] Driver applications, race results, gallery sign-in and the stint planner still work
- [ ] Settings switched to the live server and approved by: ____________
