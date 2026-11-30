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

## The chat as the AI reads it, and the admin's order details (shops, Prompt AD)

Every message of ours in the history (`App\Ai\ConversationHistory`) and in the chat summary
(`App\Ai\ConversationMemory`) is marked by its sender: `[AI]` (origin `ai`), `[Admin]` (Inbox origin `agent`, the
phone, or an Inbox message from before origins were kept) or `[Otomatis]` (welcome, follow-ups, shipping notices,
payment instructions, the resi message of Otomatisasi tahap). The model is told the newest `[Admin]` message wins. The
marks are taken out of an answer before it is sent (`ConversationHistory::unmark`).

`App\Ai\AdminFacts` (lead #1251, 30-11-2026, replacing the CS hold of Prompt AB): a message an admin wrote by hand
with a clear total or shipping cost (`App\Ai\CsDetails`: total, ongkir, diskon, and COD/transfer, "Produk:" and
"Warna:/Varian:" lines when plain) is kept as activity `admin_facts` with the message. The newest such message wins.
While they hold, for a shop:

- the server prices nothing (`LeadQuote`), the COD check and the "yes to the summary" recording are skipped, the
  shop's tools (`cek_ongkir`, `catat_pesanan`) are not offered, and there is no shipping handover;
- the model gets the details as RINCIAN PESANAN DARI ADMIN with the rules: answer product, shipping and resi
  questions without changing the numbers; a change, bargaining, a complaint or anything contradicting the admin goes
  to CS (`serahkan_ke_admin`);
- an answer with an amount that is not the admin's or the shop's data (an older AI reply or the summary does not
  count) is written again once, then goes to CS; so is an answer saying the shipping is being checked;
- a buyer's yes ("Iyah sudah sesuai") gets one reply, `AdminFacts::AGREED_REPLY`, without a model call; the lead gets
  `cs_order_agreed` ("Pembeli setuju", with the amounts), CS gets a push, and "Hubungkan resi" starts from the total.
  The AI records nothing (catat_pesanan always prices the shipping again), so CS records the order; no Purchase
  comes from the AI. A second yes is answered by the model as a plain acknowledgement.

They do not expire with time. They end when an order is recorded or a new draft order is made after them, a parcel
is booked or linked or the lead enters the shipping stage after them (`ClosedOrder` takes over), the lead is
cancelled, the buyer sends a form's order message, or CS presses **Batalkan** next to "AI memakai rincian dari admin"
in the Inbox (`admin_facts_cancelled`; a newer admin message with details is used again).

The pause after an admin's message is the usual "AI diam setelah balasan agen" (5 minutes unless set). The setting
"Batas CS menangani pesanan" (`cs_hold_hours`) is gone.

When the newest admin message promises to look something up ("kami cek dulu", "nanti dikabari"), the model is told
not to make the answer up (`AdminFacts::PROMISE_NOTE`).

`GenerateAiReply::SHIPPING_CHECK_REPLY` ("ongkir sedang dicek") is sent at most once per shipping handover
(`cs_hold`, `shipping_check_sent`); a second shipping handoff in it is silent. The handover ends when the admin writes
the details, or the order is recorded or closed.

**Possible duplicates** (`App\Ai\DuplicateOrder`, lead #1252): a lead from another number with the same name and
shipping address as a lead of the last 14 days is marked `possible_duplicate` ("Kemungkinan ganda", push to CS) when the
form is sent or the buyer writes. The AI does not process it until CS presses Serahkan kembali ke AI (`cs_hold_released`). Leads are never
merged.

**Hubungkan resi without an order** (`App\Shipping\Shipments\LinkOrder`): a lead with no `deal_value` and no
`order_items` is asked for products, shipping and total (from the agreed total, Everpro's order, or the lead). They are
saved on the lead before the parcel is linked, with item prices summing to total minus shipping, so the single
Purchase carries that value. A failed link puts the lead back as it was.

## Behaviour for existing agencies

- No welcome attachments until items are chosen.
- Pauses unchanged until set (5 minutes after an agent message, none after a handoff).
- **Changed for shops (Prompt AD):** the admin's order details above apply to every shop with no switch. The sender
  marks in the history apply to every agency.
- The property follow-ups are switched on only by the button.
- **Changed for property agencies:** a follow-up sequence step is no longer sent to a lead a person already answered
  in that stage (Inbox or phone). Inbox messages sent before this change carry no origin, so only phone replies and
  new Inbox messages count.
- Inbox messages are stored with `origin = 'agent'` and follow-ups with `origin = 'follow_up'`; labels in the Inbox and
  lead activity are unchanged.
