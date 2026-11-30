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

## An order CS handles (shops, Prompt AB)

`App\Ai\CsHold` (lead #1251, 30-11-2026). A shop order is CS's when:

- the AI handed it over because the shipping cost or destination could not be settled (activity `cs_hold`), and a
  person has answered in the chat since (Inbox `origin = 'agent'` or the phone), or
- a person wrote the order's details with a clear total ("Total: Rp213.000", read by `App\Ai\CsDetails`).

While it holds the AI sends nothing at all for the chat, whatever the agent pause says, and the model is not called.
A buyer's yes ("iya sudah sesuai", "ok lanjut") is not answered: the lead gets `cs_order_agreed` ("Pembeli menyetujui,
catat pesanan") with the total, shipping and discount when clearly written, CS gets a push notification, and the
Inbox shows "Pembeli setuju". "Hubungkan resi" starts from that total.

It ends when CS presses **Serahkan kembali ke AI** in the Inbox (`cs_hold_released`, which also clears the agent
pause), when the order closed (parcel or shipping stage) after the hold began and a new order starts (a new draft
order or the form's order message), or after `cs_hold_hours` (Arahan AI > Batas CS menangani pesanan, default 24)
since the last message CS sent in it. Before CS answers, the AI keeps answering other questions as before.

`GenerateAiReply::SHIPPING_CHECK_REPLY` ("ongkir sedang dicek") is sent at most once per hold (`shipping_check_sent`);
a second shipping handoff in the same hold is silent.

**Possible duplicates** (`App\Ai\DuplicateOrder`, lead #1252): a lead from another number with the same name and
shipping address as a lead of the last 14 days is marked `possible_duplicate` ("Kemungkinan ganda", push to CS) when the
form is sent or the buyer writes. The AI does not process it until CS presses Serahkan kembali ke AI. Leads are never
merged.

**Hubungkan resi without an order** (`App\Shipping\Shipments\LinkOrder`): a lead with no `deal_value` and no
`order_items` is asked for products, shipping and total (from the agreed total, Everpro's order, or the lead). They are
saved on the lead before the parcel is linked, with item prices summing to total minus shipping, so the single
Purchase carries that value. A failed link puts the lead back as it was.

## Behaviour for existing agencies

- No welcome attachments until items are chosen.
- Pauses unchanged until set (5 minutes after an agent message, none after a handoff).
- **Changed for shops (Prompt AB):** the CS hold above applies to every shop with no switch; property and digital
  agencies are unchanged.
- The property follow-ups are switched on only by the button.
- **Changed for property agencies:** a follow-up sequence step is no longer sent to a lead a person already answered
  in that stage (Inbox or phone). Inbox messages sent before this change carry no origin, so only phone replies and
  new Inbox messages count.
- Inbox messages are stored with `origin = 'agent'` and follow-ups with `origin = 'follow_up'`; labels in the Inbox and
  lead activity are unchanged.
