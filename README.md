# Site Failure Alerts for Laravel

The failures that cost the most make no noise. The application answers, uptime is green — and the
scheduler stopped running on Friday, the queue worker died after a deploy, or every password-reset
e-mail has been bouncing since the SMTP password changed. Nobody notices until a customer complains.

Site Failure Alerts checks every 15 minutes and e-mails you when:

- **The scheduler stopped** — `schedule:run` has not run for the minutes you choose (or never ran since install).
- **The queue is not being worked** — the oldest waiting job is too old (database queue), or too many jobs are waiting (any driver).
- **Jobs are failing** — new rows in `failed_jobs` in the last 24 hours.
- **E-mails are failing** — the mailer threw a transport error.
- **The home page is blank or not answering** — error status, timeout, or almost no visible text.

You get one e-mail when something goes wrong and one when it is back to normal. Every alert is also
written to the log — because if e-mail is what broke, an e-mail cannot tell you.

**And if the scheduler itself stops?** Then nothing scheduled can notice. So at most once every
15 minutes an ordinary web request looks at the scheduler's heartbeat (after the response has been
sent) and runs the checks only when the scheduler has gone quiet.

## Install

```bash
composer require agency-resource-keeper/site-failure-alerts
```

Add the recipients to `.env`:

```dotenv
SITE_FAILURE_ALERTS_TO=ops@your-agency.com,owner@client.com
```

Make sure the scheduler runs (you need this anyway):

```cron
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

Then:

```bash
php artisan site-failure-alerts:test-mail   # does the alert arrive?
php artisan site-failure-alerts:status      # what each check reads right now
php artisan site-failure-alerts:check       # run the checks now
```

To change the thresholds: `php artisan vendor:publish --tag=site-failure-alerts-config`.

## Privacy

The checks count rows and read dates only — never the payload of a job, the content of an e-mail
or any customer data. The package calls no outside service: the only request it makes is to your
own home page, and the only thing that leaves the application is the alert e-mail, to the addresses
you set. Its own files (state, heartbeat, lock) live in `storage/app/site-failure-alerts`.

## What it does not do

It watches one application with fixed thresholds you choose. It does not learn what is normal for
each site, rank problems across a portfolio, watch the server itself, or fix anything.

## Looking after many client applications?

[Agency Resource Keeper](https://www.ark-manager.com/) reads every site and server your agency looks
after — Laravel, WordPress, Drupal, Magento or any PHP — against its own normal, and gives your team
one prioritised list: what needs a person now, what can wait, and what can be left alone.

## Requirements

PHP 8.1+, Laravel 10, 11, 12 or 13.

## License

MIT.

## Read more

- [Why we built it: thirty years of deciding what to fix first](https://www.ark-manager.com/why-we-built-it/)
- [Laravel queue stopped processing: the jobs are waiting, nobody is working them](https://www.ark-manager.com/laravel-queue-stopped-processing/)
- [Free site failure alerts for every platform](https://www.ark-manager.com/free-site-failure-alerts/)
