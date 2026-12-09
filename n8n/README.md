# n8n workflow: Dink City emails

`dinkcity-emails.json` is one workflow with 8 nodes:

- **Booking events:** a webhook (path `dinkcity-events`) that WordPress posts each event to.
- **Every 15 minutes:** asks WordPress for bookings due a reminder (2 hours before) or a review request (after the
  game).
- **Every day at 9 PM:** asks for the day summary.
- **Build emails:** turns all of these into emails. Its code is also kept in `build-email.js`.
- **Send email:** sends them through Gmail.

## Set it up

1. In n8n, go to **Workflows → Import from File** and choose `dinkcity-emails.json`.
2. Make a **Header Auth** credential:
   - Name: `X-DinkCity-Key`
   - Value: the key shown in WordPress under **Court bookings → Settings**
3. Use that credential in **Booking events** and in the three **HTTP Request** nodes.
4. Make an **SMTP** credential for **Send email**:
   - Host `smtp.gmail.com`, port 465, SSL on.
   - User: the venue's Gmail address.
   - Password: an app password from that Google account.
5. In **Send email**, replace `YOUR_GMAIL_ADDRESS` in the From field.
6. Change the site address in the three HTTP Request nodes if yours is different.
7. In WordPress, under **Court bookings → Settings**, set the webhook URL to the production URL of **Booking events**,
   for example `https://your-n8n/webhook/dinkcity-events`.
8. **Publish** the workflow. **Save** alone only changes the draft: live webhooks and schedules keep running the
   published version.

The workflow's time zone is Asia/Manila. Change it under **Workflow settings** for another city.
