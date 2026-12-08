# Render email delivery with Hostinger

Render Free blocks outbound SMTP connections on ports 25, 465, and 587. Use Hostinger's HTTPS Mail API for invitation mail on that plan; it sends over HTTPS instead of SMTP.

## Render environment

In the `eev-workforce-api` Render service, add:

| Variable | Value |
| --- | --- |
| `MAIL_MAILER` | `hostinger` |
| `HOSTINGER_MAIL_API_TOKEN` | A Hostinger Mail API token with access to the sender mailbox |
| `MAIL_FROM_ADDRESS` | The exact Hostinger mailbox address that sends mail |
| `MAIL_FROM_NAME` | `EEV Workforce` |
| `INVITATION_URL` | The production HTTPS invitation activation page |

`HOSTINGER_MAILBOX_RESOURCE_ID` is optional. If it is blank, the app reads the token's managed mailbox list and chooses the mailbox matching `MAIL_FROM_ADDRESS`.

Generate the API token in Hostinger hPanel's Mail API access settings. The mailbox password used by SMTP is not an API token. Save the token only in Render's secret environment variable field; do not paste it into chat, source control, or logs. Save the variables and redeploy the service.

After deployment, create an invitation to a mailbox you control. A successful API response means Hostinger accepted the message and saved it to the sender's Sent folder; it does not guarantee delivery to the recipient's inbox. Check the sender's Sent folder and the recipient's spam/junk folder as part of the live check.
