# WhatsApp Messages — How They Work and Getting Changes to Live

All WhatsApp texts live in the `whatsapp_templates` table and are edited on the
**WhatsApp Messages** page. Because they are database data, a `git push` does not
carry them to live. Use the export button (section 4).

> **Rule: change messages on dev only.** Anything edited directly on live is
> overwritten by the next export.

---

## 1. What is on the page

**Messages** — full texts sent from a menu or button.
**Snippets** — short texts the system adds to client messages (and the booking
view) when a booking needs them. They can be edited but not deleted.

| Snippet | Added when |
|---|---|
| Airport pickup notice | Cape Town Airport pickup. Also the hint on Add / Edit Booking |
| After-hours notice | After-hours trip (`{amount}` = charge without the R) |
| Return trip line | Same-day round trip with a return time (`{time}`, `{place}`) |
| Return trip TBC line | Same-day round trip without a return time yet (`{place}`) |
| Google review link | Review request (`{google_review_link}`). A link, no Afrikaans |
| Facebook review link | Review request (`{facebook_review_link}`). A link, no Afrikaans |

**Review request:** in the WhatsApp menu of a booking, and offered in a popup when a trip is
marked done, unless it was sent to that client in the last 6 months. An empty link leaves its line out; with
both links empty the message is not offered at all.

The code only decides *when* a snippet is used. The wording always comes from the
stored text.

**Bank details** are the exception: they stay in Services → System Variables because
invoices use them too. The WhatsApp page links to that field.

**Fixed layout words** of the combined bookings message ("at"/"om",
"Prepaid"/"Vooruitbetaal") are not editable in the intranet. Change them
in `WHATSAPP_FIXED_WORDS` near the top of `modules/WhatsApp/helpers.php`.

---

## 2. Afrikaans

**Anything that goes to a client can be in Afrikaans; everything else stays English.**

| Has an Afrikaans box | English only |
|---|---|
| Booking / Clients menu messages to the client | Messages to passengers, the tomorrow reminder included |
| Tomorrow's Confirmations | Messages to the driver (one booking, or combined) |
| Prebooking reminder | Uber fleet manager report |
| Combined bookings message | |
| Snippets, except the two review links (Afrikaans used only inside client messages) | |

- The client's language decides which text is sent.
- **An empty Afrikaans box sends the English text.** The list shows ✅ (Afrikaans
  saved), "Sends English" (empty) or "English only".
- Ticking Afrikaans on a booking also makes the client Afrikaans. It never changes back
  by itself.

Why: speaking Afrikaans to a client and then sending an English confirmation is
confusing. A client's home language is the personal touch.

---

## 3. Where a message shows ("Shows in" column)

- **Booking page menu:** "Show in the WhatsApp menu on bookings", sent to the client
  or to the passenger.
- **Clients pages:** tick "Also show on the Clients pages" (client messages only).
  Saving refuses a ticked message that uses a booking-only placeholder such as
  `{date}` or `{cost}`, in English or Afrikaans, and names it.
- **Fixed jobs** (Tomorrow's Confirmations, Prebooking reminder, Driver, Combined
  bookings to the client or the driver, Uber report) are triggered by their own page or button and show
  "Used for: ..." read-only.

**Preview:** at the bottom of the edit form, type a booking number (empty = latest
booking) and press Preview to see the text as typed, side by side in English and
Afrikaans. Snippets use sample values (R75, 16:30, Franschhoek). Prebooking
reminders and the Uber report have no preview.

---

## 4. Getting message changes from dev to live

The dev database is never imported to live, so message changes travel as a migration
file.

1. **On dev**, press **📤 Export messages for live** on WhatsApp Messages. The button
   only shows on dev.
2. The dev server saves e.g. `migrations/20261201_1403_whatsapp_messages_export.sql`
   in its own folder, records it as done on dev, and your browser downloads it.
3. Get the file onto GitHub:
   - **Pro plan:** attach the downloaded file in the chat and say **push**. Claude adds it to `migrations/` unchanged.
   - **Free plan:** copy it into `migrations/` in the local copy, commit and push.
4. Deploy to live (Pro: **dpl**. Free: `GIT_COMMANDS.md` section 7), then on **live** run it under
   Services → Database Updates.

### What the export does on live

- Inserts or updates **every** message and snippet, matched by its key: name,
  English and Afrikaans text, menu on/off, Clients pages, send-to and order.
- **Deletes your own messages that were deleted on dev.** Built-in messages and
  snippets are never deleted.
- Running it twice changes nothing. A newer export on top of an older one leaves the
  newest version.

### Safeguards and things to know

- **Never edit an exported file.** Its checksum would no longer match and dev would
  flag it as changed (same rule as every migration).
- Export is refused while dev has pending database updates, so it never writes a column
  live doesn't have yet.
- If the server can't save the file, nothing is recorded on dev.
- On Database Updates the "How" column shows **"Exported from here"** for these files
  on dev.
- After a push deploys to dev, the pushed file simply overwrites the server's identical
  copy. No harm done.
