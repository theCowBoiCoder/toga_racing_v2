# Team events and driver availability

Managers draft a race with one or more possible dates, publish it to Discord as a poll, and see who can race. Drivers answer in Discord or on the website; both show the same answers.

Everything is off until it is switched on, and posting to Discord has its own switch.

## Settings

Lists are comma separated `id:label` pairs. The label is what managers see in menus. Put quotes around a value that contains spaces.

### Simulators

Managers look after simulators at **Manage → Simulators** (`/team/manage/simulators`). There they can add, rename and turn off simulators, and choose each one's driver role and poll channel from Discord's own list. Every new event for a simulator then goes to its channel and its role, and managers cannot pick another. Where a simulator has no role or channel of its own, the manager chooses on each event.

The server, bot credentials and manager roles are only ever set in `.env`, so nobody can give themselves manager access from the page.

**Until something is saved there**, simulators come from `simulators` in `config/team_events.php`, and a role or channel belongs to a simulator when its label is the simulator's exact name:

```env
DISCORD_DRIVER_ROLE_IDS="123:iRacing,456:Le Mans Ultimate"
DISCORD_EVENT_CHANNEL_IDS="789:iRacing,012:Le Mans Ultimate"
```

**The first save copies all of these into the database, and the page takes over.** After that, changing those entries in `.env` has no effect, and they can be removed. Roles and channels labelled anything else, such as `Academy`, are shared. They are still read from `.env`, and can be chosen for any simulator without its own.

| Change | Effect on existing events |
| --- | --- |
| Turn off | None. Polls, answers and history stay, and its drivers keep access. It is only missing from new events. |
| New role or channel | Published polls keep the old ones, and drivers with the old role can still answer until a day after the last date. Drafts use the new ones when next saved. |
| Rename | Existing events are renamed too. For a different simulator, add a new one and turn the old one off. |

If Discord cannot supply its roles or channels, they cannot be changed until it can. Names and on/off still can. Up to 25 simulators can be on at once, because Discord lists no more.

Each change also updates the choices in `/race-event`, through the queue. The page says so until Discord has accepted it, and offers to try again.

### Environment

| Variable | Purpose |
| --- | --- |
| `TEAM_EVENTS_ENABLED` | Turns on the team pages, commands and poll controls. Default `false`. |
| `TEAM_EVENTS_PUBLISHING_ENABLED` | Allows anything to be posted to Discord: polls, updates, reminders. Default `false`. |
| `DISCORD_GUILD_ID` | The team's Discord server. |
| `DISCORD_EVENT_MANAGER_ROLE_IDS` | Roles that can manage events. Server administrators are not included automatically. |
| `DISCORD_DRIVER_ROLE_IDS` | Roles that can respond, for example `"123:Esports, 456:Academy"`. Simulators' own roles are better set on the page. |
| `DISCORD_EVENT_CHANNEL_IDS` | Channels a poll may be posted to. Slash commands default to the first one that does not belong to a simulator. Simulators' own channels are better set on the page. |
| `TEAM_EVENTS_REMINDER_HOURS` | Hours before a deadline to remind drivers automatically. `0` turns this off. |
| `TEAM_EVENTS_REMIND_PARTIAL` | Also remind drivers who answered only some dates. Default `true`. |
| `TEAM_EVENTS_THREADS_ENABLED` | Lets managers open a private thread for a confirmed line-up. Default `false`. |
| `DISCORD_EVENT_THREAD_CHANNEL_ID` | Channel for those threads. Defaults to the channel the poll was posted in. |
| `TEAM_EVENTS_TEAM_CHANNELS_ENABLED` | Lets managers create a private text channel for each team. Default `false`. |
| `TEAM_EVENTS_RETENTION_DAYS` | Permanently deletes an event and everything recorded about it this many days after its last date. `0` keeps everything. |
| `TEAM_EVENTS_QUEUE_CONNECTION` | Queue connection for Discord work. Default `database`. |

It also uses the existing `DISCORD_BOT_TOKEN`, `DISCORD_PUBLIC_KEY`, `DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET` and `DISCORD_REDIRECT_URI`. `APP_URL` must be the public address, because Discord messages link to it. If the manager role, server or enable setting is missing, nobody has access. Without any driver role, only managers do.

Run `php artisan config:cache` after changing settings if configuration is cached.

## Discord setup

1. In the Developer Portal, turn on the bot's **Server Members Intent**. Without it, managers cannot see who has not answered and reminders are not sent.
2. Give the bot View Channel, Send Messages and Embed Links in each poll channel. To notify drivers when a poll is posted, make the driver roles mentionable or give the bot permission to mention all roles.
3. For discussion threads, also give it Create Private Threads, Send Messages in Threads and Manage Threads. Drivers need View Channel on that channel.
4. For team channels, also give it Manage Channels, Manage Roles and Read Message History, and let it view the simulators' categories.
5. Keep the existing Interactions Endpoint URL (`/discord/interactions`) and OAuth redirect URL. Neither changes.
6. Run `php artisan race-events:register-command`. It is safe to repeat, and needs repeating when roles or channels change in `.env`. Changes on the simulators page are sent automatically. Add `--show` to see what would be sent.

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
| "Discord menus are being updated" does not go away | `/race-event` still offers old choices. Old choices are refused, so nothing goes to the wrong place. | Check that the worker listens to `discord`, then choose "Try again". The reason is in the application log. |
| "Not found in Discord" beside a role or channel | It has been deleted, or the bot cannot see it. | Choose another on the simulators page. |
| "Team list unavailable" | The bot could not read the member list. | Check the Server Members Intent. |

Failures are also written to the application log with the event or notice ID.

## Teams and their channels

Once a date is confirmed, a manager creates each team on the event page: its name, number, class and car, and its drivers, picked from those who said they are available. Reserves, moves and anyone who is not available are handled in the full list below it.

With team channels on, each team can have a private text channel. It is made in the same category as the simulator's channel, and named after the team's number, name and event. Only the bot, the event manager roles and that team's drivers and reserves can see it. Access follows the line-up until the race starts. People added by hand in Discord are left alone.

Channels are never deleted automatically, even if the team is removed or the event is cancelled. Delete them in Discord. Discord allows 50 channels in a category.

## Participation records

The participation page keeps three facts apart: what a driver answered, whether a manager selected them, and whether they raced. Attendance stays "Not recorded" until a manager enters it. Who could have answered is recorded when each poll closes, because roles change later.

Only managers can see or export it. The CSV leaves out Discord IDs and override reasons, and each export is logged.

## Signing in

Drivers and managers sign in with Discord at `/team/sign-in`, or from **Team login** in the website footer. The link is hidden while team events are switched off or not fully set up.

## Who sees names

The poll in Discord and the event page list who answered Available, Maybe or Unavailable for each date, with the classes they picked. Anyone who can see the poll's channel can read those names. Long lists in Discord end with "+3 more"; the event page always shows everyone.

Only managers see who has not answered. The line-up is shown only to managers and the drivers in it.

## Turning it off

Set `TEAM_EVENTS_PUBLISHING_ENABLED=false` to stop all posting but keep the pages, or `TEAM_EVENTS_ENABLED=false` to switch the whole feature off. Saved data is kept and existing features are unaffected. Polls already in Discord stay visible, but their controls reply that they are unavailable.

Prefer switching off to rolling back. Rolling back the `2026_12_*` migrations permanently deletes every event and answer, and the simulators page goes back to `.env`.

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
