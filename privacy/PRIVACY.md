# ConnectStats privacy policy

*Last updated: 1 January 2027*

This policy covers the **ConnectStats** app for iPhone and iPad, the **FIT File Explorer** app for Mac, and the
ConnectStats server they use (connectstats.app).

ConnectStats is a personal project. I, Brice Rosenzweig, am its only developer and am responsible for the data
described here. I don't sell your data, show ads, track you across apps or websites, or use analytics services. The
[apps](https://github.com/roznet/connectstats) and the [server](https://github.com/roznet/connectstats_server) are
open source, so you can check what this page says.

## In short

- Your activities are stored **on your device**.
- If you connect your **Garmin** account, Garmin sends your activities to the ConnectStats server, which keeps them so
  that the app can download them.
- **Strava** and **Apple Health** data goes to your device only, never to the ConnectStats server, unless you choose to
  include your activities in a bug report.
- The server doesn't know your name or email address, unless you write them in a bug report. It knows you by the user id
  that Garmin gives it. Still, your activities show where and when you exercise, so they are personal data.
- You can [ask for everything to be deleted](#deleting-your-data).

## What the app keeps on your device

Your activities, their tracks, statistics, settings and logins.

- **Apple Health**: with your permission, the app reads workouts and health measures to show them. It writes nothing there.
- **Photos**: with your permission, the app finds the photos taken during an activity. They stay on your device unless
  you share them.
- **Location**: with your permission, used on the device to find activities near you.

The app's data is part of your device's backup, if you have one. Deleting the app deletes what it stored on the device.

## What the server keeps

Only if you connect a Garmin account. Signing in happens on Garmin's own page: neither the app nor the server sees your
Garmin password. You choose there what Garmin may share with ConnectStats.

- **Your account**: a number, Garmin's user id for you, the keys Garmin gives the server to receive your data, and what
  the server needs to recognise your app.
- **Your activities**: the summary Garmin sends (such as the sport, name, time, distance, heart rate, calories and
  start position) and the recorded file, which has the whole GPS track and the measures of your watch and sensors. If you
  allowed historical data at Garmin, this includes activities from before you used ConnectStats.
- **What is calculated from them**, such as your best efforts, and the weather at the start of an activity.
- **Notifications**: if you turn them on, your device's notification code and your choice of units.
- **Use of the server**: which requests your app made and when. This tells me whether the server works, and which
  accounts are no longer used.
- **Technical logs**: for each request, the page asked for, the time and your IP address. A record of a request that failed
  can also have your IP address and what was sent. They are used for security and to find problems.

**Signing out in the app doesn't stop Garmin.** It keeps sending your new activities until you remove ConnectStats from
the connected apps of your account in Garmin Connect.

### FIT File Explorer

FIT File Explorer shows the files on your Mac and doesn't send them to me. From version 3.6 you can also sign in with Garmin to
download your own activities from the ConnectStats server. It is then the same account and the same data as in
ConnectStats. Earlier versions could download from Garmin directly, with a Garmin login kept in your Mac's keychain.

## Bug reports

A bug report is sent only when you send it. It always has the app's log and settings, which can name your accounts and some
activities, and your device's model and system version. You can add a description, and an email address if you want an answer.

If you choose to include your activities, it also has the list of all your activities in the app with their places, health
values such as your weight, and the full recording of the last activity you opened. This includes activities from Strava
and Apple Health.

I read bug reports to find problems and answer you, and may use software tools to analyse them. I am told of a new
report by an email that has your description and your email address.

## Who else receives data

| Who | What | Why |
|---|---|---|
| Garmin | Your login, and the server's requests for your data | To receive your activities |
| Strava | Your login and the app's requests, directly from your device, if you connect Strava | To read your activities |
| [Visual Crossing](https://www.visualcrossing.com) and [Open-Meteo](https://open-meteo.com) | The start time and position of an outdoor activity, to about 100 m, without anything about you | Weather |
| Apple | The start time and position of an activity without weather, to about 1 km, from your device | Weather |
| Apple | The text of a notification, such as the sport, name, distance and time of a new activity | To deliver notifications |
| Apple or Google, the one you choose | What a map needs to be shown, from your device, under [Apple's](https://www.apple.com/legal/privacy/) or [Google's](https://policies.google.com/privacy) policy | Maps |
| DigitalOcean (London) and Amazon Web Services (London) | They host the server, its database and the recorded files. Backups are on my own storage | Hosting |
| Resend | The email that tells me of a bug report | Email |

Nobody else, unless the law requires it. Some of these companies work outside your country, and outside the UK and the EU.

## How long it is kept

| Data | Kept |
|---|---|
| Activities, recorded files and what is calculated from them | Until you ask for their deletion, or until you haven't opened the app for a year. They are then deleted in the next monthly clean-up |
| Your account number, Garmin's user id, login keys and a count of your use per day | Until you ask for their deletion |
| Garmin's messages as received | About 2 weeks |
| Details of the requests your app made | About 6 weeks, then only how many per day |
| Technical logs, notifications sent, and records of errors | About 3 months |
| Bug reports | No fixed limit: until you ask for their deletion. The files of a report sent without a description or email address are removed from the server within a day or so |
| Backups of the database (everything above except the recorded activity files) | Up to about 2 years |
| Backups of bug report files | No fixed limit: until you ask for their deletion |

## Deleting your data

- **On your device**: delete the app.
- **On the server**: send a bug report from the app, say that you want your account deleted, and give your email address so
  that I can answer. You don't need to include your activities. Everything the server has about your account is then
  deleted, except technical logs, which expire, and it is disconnected from Garmin. Say so if you also want your earlier
  bug reports deleted: they aren't linked to your account, so I look for them by your email address. This can't be undone. If you no longer have the app, open
  [an issue on GitHub](https://github.com/roznet/connectstats_server/issues) without personal details, as issues are
  public, and we'll find a private way.
- **To stop new activities only**: remove ConnectStats from your connected apps in Garmin Connect. What the server already
  has is kept as in the table above.

Deleted data stays in the backups until they expire. If one has to be restored, deleted accounts are deleted again.

What you have in Garmin Connect, Strava or Apple Health isn't changed by any of this.

## Your rights

Your data is used because you asked for it, by connecting your account or sending a report, and you can change your mind at
any time, as above. Logs and records of use are kept to run the server safely. Depending on where you live, you can also ask
for a copy of your data, for a correction, or for its use to be limited, in the same way as a deletion. You can complain to
your data protection authority, such as the ICO in the UK.

## Security

Data travels encrypted (HTTPS), and access to the server is limited to me. No system is perfectly safe. If you find a
problem, please tell me with a bug report rather than in public.

## Changes

This page changes when what the apps or the server do with your data changes. Every version is in its
[public history](https://github.com/roznet/connectstats_server/commits/main/privacy/PRIVACY.md).
