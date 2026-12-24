# Gotenberg 9

## Expense approvals

Open **Beleg ansehen** to check the original. This admin-only URL streams private files from the configured disk, including local storage and S3. Select **Freigeben** to start processing. A missing IBAN must be resolved first.

| Status | What to do |
| --- | --- |
| **PDF wird erstellt** | Wait for the worker. Before mail starts, the job gets up to three attempts with 10 and 30 seconds between attempts. |
| **PDF-Fehler** | No mail went out. Check the original and the failed job. Select **Freigeben** after fixing a temporary problem. |
| **Im Versand** | Wait. The worker has reserved this delivery and will not automatically repeat it. |
| **Versand prüfen** | Check with accounting. If they received the report, select **Eingang bestätigt** to complete approval and queue only the member notification. If they confirm it is missing, select **Wieder öffnen**, then **Freigeben**. Leave unresolved cases here. |
| **Geprüft** | The mail transport accepted the report or accounting confirmed receipt. The member notification was queued in the same transaction as the approval. If that notification itself fails, retry only the notification job. |
| **Verworfen** | The daily cleanup deletes the expense and original receipt. Use **Wieder öffnen** before cleanup to undo rejection. |

A delivery can become uncertain if a worker stops after handing mail to SMTP or the database cannot save the result. Manual actions unlock after the 120-second worker timeout. Replaying a job after dispatch cannot send another accounting email while the expense is awaiting review or approved.

The original stays unchanged. Both forms and the report generator check the file contents and decode images with GD. JPEG, PNG, GIF and WebP are supported up to 32 megapixels. The PDF uses a reduced copy of large images with a white background. For signed or password-protected PDFs that cannot be merged, keep the original and arrange manual processing or request a suitable replacement. The application never strips signatures. Gotenberg 9.0.0 lacks the signature flag in PDF info, so the [merge operation](https://gotenberg.dev/docs/pdf/merge) decides whether it can combine a document.

Production uses the existing `allinkl` mailer and `DATEV_UPLOADMAIL_TO`. Other environments keep accounting messages in the `array` transport so the default log mailer cannot record bank details or attachments.

## Deployment

- Use the existing Gotenberg 9 service. Set `GOTENBERG_URL` to its base URL and configure both `GOTENBERG_USERNAME` and `GOTENBERG_PASSWORD` if Basic Auth is enabled.
- Pause approvals before replacing workers. Check pending and failed accounting jobs from the previous release against actual deliveries. The old release marked expenses approved before dispatch. The new worker only sends expenses queued through **Freigeben** and never resends approved records. Old image-compression jobs finish without touching originals.
- Rebuild the application container for GD WebP support and the Vite assets. Replace all old web and worker instances before resuming approvals. No schema migration or new environment variables are required.
- If the old application ran against Gotenberg 9, check PDF receipts processed during that interval with accounting. The [removed v8 merge route](https://gotenberg.dev/docs/getting-started/upgrade) returned HTTP 404 and the old app could save the error as a PDF. Existing reports are never automatically resent.
- Use the database queue on the same connection as the expenses table. Leave `DB_QUEUE_CONNECTION` unset for this default. Both approval and member notification rely on the queue insert committing with the status change. Keep the queue retry interval above the 120-second worker timeout. The default is 150 seconds. Each Gotenberg call allows 5 seconds to connect and 40 seconds overall.

[HTML conversion](https://gotenberg.dev/docs/chromium/convert-html) uses A4, embedded Vite CSS and a multipart logo or inline receipt image. PDF receipts use a separate merge request to preserve every cover and receipt page. Only HTTP 200 responses with the PDF media type, header and end marker reach storage or the one-hour team cache.

Restrict [service access](https://gotenberg.dev/docs/configuration) to the application network. For a dedicated instance, allow 32 MB request bodies for the default 12 MB uploads and base64 expansion, disable remote downloads and deny Chromium outbound network access. Check existing department descriptions for external resources first.

## Local verification

Tested with Gotenberg 9.0.0 and 9.16.0 Chromium. Use an isolated test instance only. The signed receipt test creates a temporary test certificate in memory.

```bash
docker run -d --rm --name lfv-gotenberg9-check \
  -p 127.0.0.1:33099:3000 \
  -e CHROMIUM_DENY_PRIVATE_IPS=true \
  -e CHROMIUM_DENY_PUBLIC_IPS=true \
  gotenberg/gotenberg:9.16.0-chromium
npm run build
GOTENBERG_TEST_URL=http://127.0.0.1:33099 php artisan test
docker stop lfv-gotenberg9-check
```

Without `GOTENBERG_TEST_URL`, the real-service tests are skipped. Synthetic PDF samples are written to `storage/framework/testing/gotenberg/`.
