# AI welcome attachments, property follow-ups, and handing a chat to a person

## Welcome brochure and price list (Arahan AI > Lampiran sambutan)

`tenants.ai_settings.welcome_assets` holds up to two Pustaka media items (`AiSettings::welcomeAssets()`). The media
library has no tags, so the agency picks the items in the settings form instead of tagging them "sambutan".

The first automatic reply to a lead carries them, after the text, when all of these hold:

- the channel is in Auto mode (Draft mode never adds them: the agent decides what to send);
- the client's message is not a plain acknowledgement ("ok", "siap");
- `leads.ai_welcome_sent_at` is empty and the lead has no earlier `ai_reply` activity (a lead the AI already answered
  before the setting was chosen does not get them later);
- the items are still active.

The model is told (`GenerateAiReply::WELCOME_NOTE`) that the items follow its message, so it can say so. After the
reply is really sent, `ai_welcome_sent_at` is set; a reply that is held (guard, pause, no free route) does not set it.

## Built-in property follow-ups in one click

`App\FollowUps\PropertyFollowUps::enable()` (Follow-up > "Follow-up properti bawaan" > **Nyalakan semua**):

- switches on the starter rules from `config/industries.php` (Sapaan H+1 in Lead baru, Tanya kebutuhan H+3 in
  Dihubungi, Tawarkan survei H+7 in Terkualifikasi) and the survey reminder H-1;
- keeps the wording an agency changed; a starter rule it deleted is made again with the built-in text, unless its
  stage no longer exists or the plan's follow-up limit is reached (reported in the notification).

A sequence step stops for a lead when:

- the client wrote back since entering the stage (every agency, unchanged);
- **property agencies only:** a person answered since then, from the Inbox (`wa_messages.origin = 'agent'`) or from
  the WhatsApp app on the phone (`from_phone`). Logged as skipped, "Agen sudah menangani chat ini".

The survey reminder still goes in both cases. Follow-up messages are now marked `origin = 'follow_up'`, so they never
read as a person. A shop's follow-ups (payment reminders) keep their schedule after an agent writes.

## When a person handles the chat

| Setting (`ai_settings`) | Default | Effect |
| --- | --- | --- |
| `agent_pause` (minutes) | `whatsapp.ai_after_send_pause_seconds` (5 minutes) | After an agent sends from the Inbox or the phone, the AI does not send on its own for this long. |
| `handoff_pause` (minutes) | 0 | After the AI hands a chat to a person, it stays out of that chat for this long. 0 keeps the old behaviour: later questions the knowledge covers are still answered. |

Typing in the Inbox still pauses the AI for `whatsapp.ai_typing_pause_seconds` (1 minute after the last keystroke).
While a chat is paused (`wa_conversations.ai_paused_until`), an automatic answer is kept as a pending suggestion in the
Inbox with the reason "Agen sedang membalas chat ini, AI tidak mengirim sendiri" and is not sent.

### Shipping cost or total already written by an admin (shops)

When a person (Inbox `origin = 'agent'`, or the phone `from_phone`) wrote a message naming "ongkir" or "total" with an
amount after the current order started, and the order is not recorded and has no parcel or shipping stage
(`App\Ai\AdminAmounts`, Prompt AE, lead #1251):

- the AI never sends "ongkir sedang dicek" and does not hand the chat over again for the shipping or the destination;
  nothing is priced or COD-checked by the AI and the shop tools are not offered;
- the buyer's acceptance (a plain yes, "iya sudah sesuai", "ok", or only the way of paying, "COD", "transfer aja")
  records the order without the model (Prompt AF): the usual order action (`RecordOrder` with the admin's figures),
  products, variant, quantity and address from the chat and the lead with the admin's product line, "Warna:",
  "Jumlah:", "Alamat:", "Nama:" and courier winning; the admin's total and paid shipping ("Diskon ongkir" taken off)
  are written as they are (`shipping_cost_source` null, activity meta `rincian_admin`), never priced again, also where
  the destination cannot be priced. The stage moves as for any closing (one Purchase), a transfer gets the usual
  payment instruction with the admin total and is never taken as paid, and no COD check is sent again;
- the way of paying unknown (buyer's reply, admin message, lead): only that is asked, once, then the order is recorded;
- a yes inside the agent's pause is answered once the pause ends (the reply job runs again then);
- resi otomatis runs as usual, collecting the admin total on COD (`Shipments::draft` goods = total less shipping); when
  it cannot be made (place not found, courier unclear, address part missing) the order stays recorded, the lead stays in
  the list of resi to make by hand, and CS gets a notification "Pesanan perlu resi manual" with the reason;
- totals that disagree or cannot be read for certain: the short "Baik kak, pesanannya kami proses ya 🙏", a handoff and
  a notification "Pesanan perlu dicek CS"; the model itself never says the order is processed (such an answer goes to CS);
- other messages are answered as usual, but an answer naming another shipping cost or total is not sent and goes to CS;
  an answer saying the shipping is being checked is written again once.

An order starts when the lead is created, a draft order is written, the buyer sends a form's order message, or the
previous order was recorded or ended. It ends when the order is recorded or closed, or a new order starts. Nothing is
stored; chats without such a message behave as before.

## Behaviour for existing agencies

- No welcome attachments until items are chosen.
- Pauses unchanged until set (5 minutes after an agent message, none after a handoff).
- The property follow-ups are switched on only by the button.
- **Changed for property agencies:** a follow-up sequence step is no longer sent to a lead a person already answered
  in that stage (Inbox or phone). Inbox messages sent before this change carry no origin, so only phone replies and
  new Inbox messages count.
- Inbox messages are stored with `origin = 'agent'` and follow-ups with `origin = 'follow_up'`; labels in the Inbox and
  lead activity are unchanged.
