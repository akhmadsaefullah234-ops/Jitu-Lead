# Shop AI: photos, videos and closing orders without a person

For shops (`industry = retail`) only. Property and digital agencies are unchanged.

## Closing an order

The AI closes a COD order by itself, at any hour:

1. `catat_pesanan` with the status `draft` writes the order to the lead and moves it to Order masuk.
2. The buyer confirms with "ok", "sesuai" and the like. `OrderConfirmation::pending` then records the order
   (`catat_pesanan` with the status `konfirmasi`, through `RecordOrder`).
3. A COD order moves to **Dikemas & dikirim** and a transfer order moves to **Menunggu pembayaran**.

### Konfirmasi ulang sebelum closing COD (`App\Ai\CodCheck`, since 29-11-2026)

A switch per agency on Pengaturan & Alat > Mode AI (`tenants.ai_settings.cod_check`, shops only). It is **off** for
every agency, existing or new: no template, seeder, settings copy or migration sets it, and no tenant id is written
in code. It was asked for Quicker Sport (tenant 7) and is turned on there by hand after the owner approves the deploy.
With the switch off nothing above changes.

With it on, a COD order needs two replies from the buyer. Transfer orders are not touched.

1. The first message is unchanged (summary, shipping, total, address, the way of paying asked).
2. A reply that picks COD records nothing. `CodCheck::compose` builds the check from the order and a fresh shipping
   check: `*Konfirmasi pesanan*`, items, recipient, phone, full address, price, shipping (before the promo), the
   shipping discount, `*Total bayar*`, `Pembayaran: *COD*`, and `CodCheck::CLOSING` word for word. Once it really goes
   out (sent automatically, or sent by an agent from the Draf suggestion), the lead gets the activity
   `order_check_sent` with the message id and the order it shows.
3. Only an OK/SESUAI (`ReplySignals::confirmation`, also "ok COD") written after that message, with the check being
   the last thing the chat sent, records the order (`CodCheck::verdict` = approved). Since 29-11-2026 (Prompt R)
   `CodCheck::agrees` also takes any mix, in any order, of the yes words with `AGREE_EXTRA` (kirim, proses, lanjutkan,
   ditunggu, aman, "di kirim/di proses/di tunggu"), greetings, `FILLERS` (paketnya, segera, silahkan, sdh, COD...),
   emoji and punctuation, up to 12 words ("ok siap kak sudah sesuai, silahkan di proses ya min"). A "?", a number, a
   `BLOCKERS` word (jangan, belum, nanti, besok, tapi, ganti, alamat, foto, rekening, resi...) or any unknown word makes
   it no OK: the model reads it and the check keeps waiting. Only a waiting check uses these words; `ReplySignals` is
   unchanged for every other flow. Then the lead moves, the
   automatic waybill and the Purchase event follow as before.

The guard is in code, not only in the prompt:

- `ShopTools::run(catat_pesanan, status konfirmasi)` holds every COD order in `checks()` instead of recording it
  (result `menunggu_konfirmasi_cod`); `GenerateAiReply` then sends the system's check instead of the model's words
  (a short answer to a question may stay in front, `checkPreface`). Only the approved OK runs it with `$checked`.
- `OrderConfirmation::pending` returns `checkFirst` for a COD order without an approved OK (an "ok" to the first
  summary), so the check goes out and nothing is recorded.
- A reply that only picks COD ("Cod", "COD ok", "sesuai, COD", `CodCheck::choosesCod`) gets the check without
  calling the model, so a failing model never blocks it; a longer COD reply falls back to the same check when the
  model fails or answers nothing.
- A question while a check waits is answered with `CodCheck::REMINDER` added. An "ok" after anything other than the
  check is `resend`: the short check goes out again. An "ok" after unanswered buyer messages (an address change) goes
  to the model, which asks for a new check through `catat_pesanan`. A changed draft order while a check waits also
  gets a new check.
- Moving to transfer while a check waits writes `order_check_cancelled`; the transfer flow is the old one. Transfer
  to COD before paying gets a check.
- A "konfirmasi admin" zone still goes to a person, without a check.
- The "Order masuk" follow-up of a lead whose check waits is not stopped by the reply that asked for the check, and
  ends with `CodCheck::REMINDER`.
- The check and the reply that closes its order may go beyond `MAX_AUTO_PER_HOUR` by `CodCheck::EXTRA_PER_HOUR` (3).

Tests: `tests/Feature/CodCheckTest.php`.

### Orders already closed (`App\Ai\ClosedOrder`, Prompt S, 29-11-2026)

Found on lead #1235: the order closed on "Cod" before #148, CS linked the resi, and the buyer's "Siap" after the switch was
turned on got a second order check. These rules hold with the COD switch on or off.

An order is **closed** when the lead has an active parcel (`Shipment::latestFor`: not cancelled or failed, booked here
or linked by hand) or the lead is in "Dikemas & dikirim" or later ("Selesai"), however it got there (CS too).

- `catat_pesanan` (konfirmasi or draft) on a closed order is never held for a check, recorded or moved. The same order
  (or a bare acknowledgement) returns `sudah_tercatat`, which tells the model to answer normally without summarising;
  a different order (a change or cancellation) returns `perlu_cs` and the chat goes to CS (`ai_handoff`).
- The prompt gets "PESANAN SUDAH CLOSING" (with the resi or stage) so "siap", "ok", "terima kasih" get a short reply.
- An "ok" never agrees to a summary or check sent after the order closed (`OrderConfirmation::summaryOrder`), unless the
  buyer started a new draft order after it closed.
- A check still waiting stops counting once the order closes another way after it (`order_check_cancelled`).
- A new order stays possible: `pesanan_baru` true on `catat_pesanan` (a new order form sets it). After "Selesai"/"Batal"
  anything is recorded; while a parcel is out only a different order (an extra unit); the same order word for word
  goes to CS.
- `RecordOrder` never writes an `order_recorded` with the same content as the last one (items, variant, quantity,
  address words, courier, way of paying), for transfer too. Each new `order_recorded` keeps that content in `meta.isi`.
- Before a closed order, a changed order (not yet shipped) goes through the COD check as before.

Purchase: `PipelineConversions` sends a Purchase only when the lead **enters** a stage mapped to Purchase, with event_id
`lead-{id}-Purchase-{order activity id}`. Recording again while the lead stays in "Dikemas & dikirim" sends nothing,
but a lead moved back and into shipping again after a second `order_recorded` got a new event_id and so a second
Purchase. `ClosedOrder::purchaseOrderId` now gives an order that repeats the one before it (same content, or for older
activities the same text after "dicatat oleh …:", with no "Selesai"/"Batal" in between) the first one's id, so Meta
dedupes it. Tests: `tests/Feature/CodCheckTest.php` (closed orders), `tests/Feature/PipelineConversionsTest.php`.

No step depends on the time of day. The only setting that holds AI replies is Arahan AI > Jam malam, which is off unless
the agency turns it on.

The AI still hands the chat to a person for:

- a payment that has to be checked (transfer proof, or a claim that the payment arrived);
- a complaint or a handoff word;
- an expedition the shop doesn't use;
- a shipping cost that can't be priced;
- a question that neither the knowledge nor a tool answers.

## Photos and videos (`App\Ai\MediaRequest`)

A buyer may ask to see the product, for example "ada fotonya?", "real pict", "gambar" or "videonya". In that case:

- `MediaRequest::pick` chooses up to two library items for the product of the chat. It matches the product name in
  the item's title, description or folder, puts the buyer's variant first, and prefers a video when one was asked
  for. Without a product, it only picks items named in the buyer's own words.
- `MediaRequest::videoLinks` reads the video links (YouTube, TikTok, Instagram, Vimeo, Google Drive, Facebook) from
  the knowledge the AI was given.
- When either one finds something, the model gets `MediaRequest::NOTE`: send the item with `LAMPIRAN: <id>` or
  quote the link, and don't hand off.
- If the model still calls `serahkan_ke_admin`, it is asked once more. After that the buyer gets a fixed line,
  "Ini foto produknya ya kak 😊" with the photo, or "Ini videonya ya kak 😊" with the link, and no handoff is logged.
- An answer that attaches nothing and has no link gets the picked photo added.
- When the library has no photo of the product and the knowledge has no video link, nothing changes: the chat goes
  to a person.

The shop prompt has the rule `MediaRequest::RULE` whenever the shop has library items.

The model sees at most 30 library items (`GenerateAiReply::MAX_LIBRARY_ITEMS`). For a shop, the items of the chat's
product come first (`MediaRequest::rank`, out of the first 300 active items). That way a large library still shows
the product's own photos. A shop with 30 items or fewer sees the same list as before.

## The address check and the order form's RT/RW (Prompt U, lead #1216)

The order form writes the buyer's own RT/RW box after "RT/RW " (`FormFields::address`). The AI's check only knew two
numbers after it, so "RT/RW 1 rw 02" was refused: the form's draft order was not written, and "Cod" got a request for
the whole address. Now:

- `AddressCheck::rtRw` reads an RT/RW the way buyers type it and writes it one way: "1 rw 02" → 001/002,
  "RT/RW RT 22" → 022, "RT.02/ RW. 43" → 002/043, "003/\001" → 003/001, "O2/03" → 002/003 (the letter O as a zero),
  an RT alone ("001", "8", "36") and four digits "0605" → 006/005. Empty, "-", 0 and 000/000 are still no RT/RW.
  `hasRtRw`, `textHasRtRw` (also "RT/RW <box>" in a text, `RT_RW_LABELLED`) and the form all use it.
- A house number or landmark typed in the RT/RW box ("No 31", "No. 12 samping KTR pos") is not an RT/RW:
  `AddressCheck::houseInRtRw` counts it as the house number or landmark, and the form writes it without "RT/RW".
- An address with parts (`shipping_address_parts`, from the form or the chat) is judged by its parts, with the rule
  of the lead list, Buat resi and resi otomatis (`AddressCheck::leadNeedsLandmark`): `ShopTools::addressParts` gives
  the lead's parts when the order goes to the lead's address, `ShopTools::addressGap` judges it. catat_pesanan,
  the COD check (`CodCheck::compose`) and the form's draft (`OrderConfirmation::fromForm`) all go through it. An
  address typed in the chat without parts keeps the AI's text rule.
- The form (`FormFields::prepare`) tidies the RT/RW box on submit and never refuses a buyer for how it is written;
  "landmark_if_no_rt" still refuses only an empty or zero RT/RW without a house number or landmark.
- When only a part is missing, only that part is asked: the tool result says `ShopTools::ASK_RT_RW` or
  `ASK_LANDMARK` with `bagian` (`rt_rw`, `landmark`), `OrderConfirmation::problem` turns it into "RT/RW" or "nomor
  rumah atau patokan", and the system's reply is `OrderConfirmation::askPart` ("RT/RW-nya berapa kak? Kalau tidak
  ada RT/RW, boleh nomor rumah atau patokannya."). A form whose address lacks that part gets no draft; its first
  message is the summary with that question and the way of paying (`OrderConfirmation::FORM_GAP_NOTE`).

Tests: `tests/Feature/FormRtRwTest.php`.
