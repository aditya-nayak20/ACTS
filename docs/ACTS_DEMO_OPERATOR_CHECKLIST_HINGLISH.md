# ACTS Demo operator checklist (Hinglish)

**Live Trading OFF.** Yeh actual provider permission ya virtual funds
verify hone ka claim nahi hai. GitHub fixture tests aur user PC demo account
alag hain. Kisi bhi step par real-money key, live order ya paid fallback use
nahi karna.

## 1. Local baseline pehle

- ACTS ka correct project folder confirm karein (My_TradingBrain alag repo).
- Correct 64-bit PHP 8.3+ CLI, mysqli/curl/openssl; dedicated Oracle MySQL
  8.4 LTS preferred. Existing separate MySQL data ya MariaDB ko overwrite
  nahi karna. Verification:
  `php scripts/verify-local.php --connection-only`
- `php scripts/verify-local.php` se applied migration checksum check.
  Pending/mismatch aaye to rukna; existing DB ka private backup aur separate
  restore verify kiye bina migration nahi. Migration history edit nahi.
- Paper entries paused; demo order/automation flags OFF. Demo connection
  flag sirf independently authorized local read-only test ke liye.
- Sign in to ACTS admin, open **Demo Readiness → Local preflight checklist**.
  CLI alternative: `php scripts/check-demo-local-preflight.php OWNER_ID`.
  Is diagnostic ka exit 2 expected hai: actual provider capability unverified.
  Report API credentials decrypt nahi karti aur network request nahi bhejti.

## 2. Owner-specific sandbox read-only checks (separate approval)

Report mein provider, actual saved plan ID aur logged-in owner se command
automatically banti hai. Kisi aur user ka ID manually select nahi karna.

1. API Settings mein **sandbox** profile locally configure karein, key/secret
   chat ya command line mein paste na karein. Profile metadata ON hone se
   actual key permission verify nahi hoti.
2. Paper entry stop aur order/automation OFF ke saath explicit read-only
   demo connection check: report ka
   `php scripts/demo-exchange.php account PROVIDER OWNER_ID`.
   `DEMO_ACCOUNT_VERIFIED` sirf account connectivity proof; balance, fees,
   order acceptance nahi.
3. Saved wallet baseline review:
   `php scripts/demo-wallet-reconciliation.php check PROVIDER OWNER_ID`.
   Missing pristine opening baseline ho to separately review/capture via
   `php scripts/demo-wallet-reconciliation.php baseline PROVIDER OWNER_ID "CAPTURE DEMO OPENING"`.
   Existing history ko reset/refund ya old key baseline ko new key ke
   account se match mat samjhein.
4. Recorded order history aur terminal fill gaps inspect karein. Unknown
   status ko order retry samajhkar duplicate submit nahi. Local history
   `php scripts/demo-exchange.php history PROVIDER OWNER_ID`.
5. Dashboard se actual saved enabled approved strategy pair configure karein.
   Preflight list mein actual plan ID ho tab public basic filter capture
   `php scripts/demo-instrument.php OWNER_ID PLAN_ID`. Isse only basic
   quantity/tick/notional evidence milti hai; current signed fee, relative
   price band ya actual order acceptance verify nahi hote.
6. Historical fee/band/book receipts report mein integrity-only hain, even
   if profile revision metadata matches. Actual credential-bound read-only
   full capability attestation abhi pending hai. Bybit Demo signed fee
   endpoint availability unverified; unavailable ho to fail closed. Binance
   non-null reference-price evidence bhi actual account/source par verify
   honi chahiye. Fee ya market value guess karke order nahi lagana.

## 3. Real demo pilot ki boundary

- Protective reserved/consumed/queued/monitor fixture pipeline actual local
  execution nahi hai. Local account read, actual filters/fees, explicit
  sandbox operator authorization, status-only recovery and actual
  reconciliation verify kiye bina protective demo activation nahi.
- Pilot 10–15 days actual local testing pending. Local PC scheduler uptime
  report, terminal fill reconciliation, P&L aur no-duplicate proof chahiye.
- Live release independent safety review aur explicit user permission ke
  bina nahi. Neither fixture PASS nor demo profit guarantees future profit.

### Full read-only capability check (implemented, actual local run pending)

After verified backup/migrations, approved **enabled** saved plan and
matched owner-bound opening baseline/history, keep paper entries paused,
demo orders + demo automation OFF, demo connection flag ON only for this
separately authorized read-only check. Use the exact owner/plan command
shown on Local Preflight:

`php scripts/demo-capability-check.php OWNER_ID PLAN_ID "CHECK READ-ONLY DEMO CAPABILITIES"`

One explicit local CLI run only. It reads fixed sandbox account, public
symbol metadata, signed BUY/SELL fees, public BUY/SELL bands and best bid
book; no submit/cancel or scheduler. Current profile revision and source
provenance are bound in the append-only receipt, raw account body/keys not
printed or recorded. If any source fails, a failed latest receipt is
recorded and older success is not a fallback. No order admission is granted.
A fixture receipt is NEVER actual provider access. Bybit Demo signed fee
endpoint still needs actual local test; unavailable means fail closed.

### Protective evidence prerequisite (no execution authorization)

Local Preflight now shows each enabled approved pair's protective evidence
state. New read-only receipts bind the exact saved plan row plus current
owner, profile generation/seal and verified opening/terminal history.
Legacy v1 receipts remain readable but require a new explicit capability
check. A failed latest receipt, changed plan/profile/opening/history,
incomplete reconciliation or expired source window blocks this prerequisite.
Receipt freshness is short (10 seconds for fee/band/book and 15 seconds
for account observation); this is not a reusable execution ticket. The
page only checks DB evidence and never reads/decrypts keys or sends HTTP.
A fixture result cannot satisfy actual LOCAL evidence. Even
LOCAL_READ_ONLY_EVIDENCE_MATCHED_NOT_AUTHORIZED is not order permission.
Separate per-attempt consent and transaction-local fresh verification,
actual local adapter/acceptance, status-only recovery and pilot remain
pending. Do not enable demo orders or automation for this check.

### One-run fixed protective preview (separate operator consent)

Agar verified terminal demo BUY lot available hai, separate capability check
aur baad mein old receipt se trigger calculate mat karein. Local Preflight
mein saved plan ka command ek hi read-only run mein fresh account/filters/
fee/band/book evidence + current oldest FIFO lot ka exact SL/TP/HOLD
preview deta hai:

`php scripts/demo-protection-local-preview.php OWNER_ID PLAN_ID "PREVIEW ONE READ-ONLY DEMO PROTECTION"`

Same provider lock; one set of five read-only sandbox requests, exact
capability receipt and account/history match; quantity/limit/fee-adjusted
net quote and dust remainder only. NO_POSITION is normal on an empty
account. If a frozen trailing rule exists, this preview still only evaluates
fixed SL/TP and cannot assert trailing readiness. Paper entries paused and
demo orders/automation OFF remain mandatory. No reservation, journal,
submit, cancel, scheduler or execution permission. This is an actual local
operator acceptance step, not a reusable order authorization. Until the
local account capability is confirmed and a separate protective execution
adapter and pilot are authorized/tested, stop here.


### Live readiness: pilot provenance (migrations 089–090)

Demo scheduler ke purane runs historical review mein rahenge; unmein
source-mode / configuration identity proof absent hai. Naya journal start
aur finish par current saved pair plan generation, approved strategy
configuration, current sandbox profile revision and encrypted seal hash
match karta hai. Plan save / OFF-ON aur same-key profile rotation purani
coverage ko current acceptance nahi banate. Fixture mode kabhi LOCAL
scheduler evidence nahi. Current matching minutes sirf recorded run
coverage hain: actual uptime, remote balances, all activity, profitable
performance ya real order permission ka proof nahi. No inherited pilot
approval. Live dashboard additionally shows historical days separately.
Verified backup/restore ke baad migrations apply karna; actual 10–15 day
local pilot abhi pending. Live OFF remains unconditional.

### Live advisory: current account evidence versus historical P&L

All-account historical P&L aur disposal ko current local pilot proof
nahi samjhein. Readiness ab har enabled approved plan ki latest exact
capability receipt ko current profile revision/seal, exclusive owner
baseline, verified complete terminal history aur expected account
balances se match karti hai. Koi raw key/digest/balance dump ya remote
request nahi. Failed latest, changed profile or plan, changed history,
fixture/legacy or missing receipt means review required, no older fallback.
Current-key P&L means historical matched ACTS fills for **that key only**,
not current remote balance or current profile revision execution evidence.
Per-pair inventory is replayed, and disposal must be on an enabled pair;
older other-account profits cannot satisfy it. Old order journals do not bind creation mode/profile revision, so those remain an explicit unattested blocker. Actual authorized local pilot remains a separate step; Live OFF.

### Future journal creation provenance (091)

Existing manual/automatic sandbox gateway and isolated protective fixture
gateway now record immutable creation mode, owner/provider/key digest,
profile revision/seal, opening baseline hash and exact journal intent
with structurally hashed evidence at the already-existing journal stage.
No new permission, transport, order path or live enable. Ordinary status/
cancel/fill processing leaves these creation fields unchanged. Existing
rows have NULL proof, never retroactively tagged. If same key is re-enabled,
earlier revision remains historical. The Live advisory counts current-local,
current-fixture, earlier, legacy, changed-baseline and integrity/mode review
separately; only complete current local journal provenance qualifies its
narrow evidence check, never actual remote activity or release approval.
Do not clear old account history to make the report pass. Backup/restore
before migration and actual local operator acceptance still required.


### Fixture transport isolation (092)

New demo journal has an independent source-mode marker and scope hash.
Ordinary status/cancel, fill reconciliation, automatic status recovery and
hourly queue all refuse TEST_FIXTURE_ONLY records outside the exact
disposable fixture environment. A copied local DB cannot use them as
exchange orders. If source marker and scope disagree or hash/intent is
corrupt, review required; never guess a new order or retry. The separate
older protective fixture link remains effective. Existing legacy rows
without a mode/receipt are not rewritten; valid local legacy and local
journal status/cancel keep their existing path (still require owner/key
checks). Source evidence is DB-structural, not cryptographic attestation
against a privileged DB administrator altering all records. No new order
permission or live access. CI also checks an isolated local-named DB copy
with curl_exec disabled, never the user's local database or actual API.

### Rule-based trader paper decision visibility (093)

My paper plans se **Detailed saved trader decision evidence** page open.
Har owner ke latest 50 saved events: exact saved strategy version/rule and
min movement, decision time three normalized candle closes (1m) with
IST-first/UTC labels, actual feed/data check (stale, gap, incomplete),
rule signal, fixed protective override, selected side, NO TRADE reason.
Successful new simulated fills only link if exact owner/plan/strategy/
pair/candle/idempotency identity and settlement fields match. A replay
records one NO TRADE per candle/reason with an existing fill link, never
a new fill. Successful locked settlement stores actually used risk
settings, order cap and drawdown gate state. Failed risk decisions show
saved reason only, not guessed values. Same check-bucket reason retains
first event; later repeated input not retrofitted. Legacy records before
093 show explicit missing inputs; corrupt proof shows review required.
No AI, rule mutation, data recapture, network, order execution or new
authorization; source fixture label never actual local proof.


### Decision summary filters

Detailed trader decision page now has rolling last 1/7/15 recorded days
and owner-owned saved pair/strategy selections. Summary max 500 matching
events; above that, no partial total is shown, narrow filters. Details
max 50. Counts split verified snapshot setup/version, data checks, outcome
reason, source mode, replay, legacy and integrity review. Unique new fills
are exact verified links only; replays never counted as new. Current-wallet
matched subset also requires saved funding/cash/holdings/reservation
reconciliation at report time; it is not past wallet proof, strategy
profit, win rate or actual uptime. Missing/tampered evidence not promoted.
No AI or actual order.


### Reconciled strategy attribution

Strategy Comparison ab historical sell-label comparison se alag
conservative realized simulated results dikhata hai. Paper wallet pair-wide
weighted-average cost use karta hai, individual strategy lots nahi. Entire
owner wallet ledger ID sequence (max 5000 fills) replay: immutable opening
receipt, price/quantity rounded gross, exact simulated fee, allocated
buy cost, current cash/holdings/reservations. Only homogeneous entry
inventory closed by same strategy gets realized P&L attribution; mixed
or cross-strategy sale excluded until flat. Date filter uses closure time;
previous entry cost retained. Missing historical funding or mutated
released cost means review, no attributed total. No profit inference
from signals, no live readiness, and INR/USDT never combined.
