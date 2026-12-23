# Subscribers by month

Manage → Reports → **Subscribers** (administrators only). **Download CSV** gives the same table.

## What a number means

- **Active** is people holding a plan at the **end of the month** whose end date had
  not passed that day. The month in progress is counted as of now ("so far").
- **Paying via PayPal** and **Granted by hand** split Active by where the person's
  latest plan change came from. They add up to Active.
- **Started**: active this month-end and not at the last one. **Ended**: the reverse.
  Someone who lapses and returns is counted in both.
- A person who stops paying stays Active until their end date, which includes the
  grace period (default 14 days). So a lapse shows up in the month the date passes,
  not the month the payment failed.

## Where it comes from

Every change to who holds a plan is recorded (plan, end date, and whether PayPal or a
person made the change) in `pcle_plan_events`. A month is recomputed from that
history each time you open the page; no scheduled job runs and nothing is stored per
month, so a fix to the history corrects every month.

## Limits

- **History starts the day this was deployed.** People already holding a plan then
  were recorded as of that day. Earlier months are not guessed and are not shown.
- Deleting a person deletes their history, so past months can drop by one.
- Plan changes made directly in the database, outside the Armory, are not recorded.
- It counts holders of any plan, including ones you assigned by hand. Use "Paying via
  PayPal" for revenue-bearing subscribers.
