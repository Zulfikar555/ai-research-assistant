#!/usr/bin/env bash
# EthioDeploy start command: migrate, background the queue worker and
# the scheduler in the SAME container, then start the web server.
# Addons are private to the project, so a separate worker project could
# not reach the database or Redis, and EthioDeploy has no cron service —
# this is why everything runs here. Background processes are not
# restarted on their own if they crash; check the Logs tab.
set -e

php artisan migrate --force

php artisan queue:work redis --queue=telegram,academic-search,ai-analysis,mendeley --tries=2 --timeout=300 --sleep=3 &
php artisan schedule:work &

exec ethiodeploy-start
