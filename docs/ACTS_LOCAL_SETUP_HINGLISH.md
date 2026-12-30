# ACTS: Windows / XAMPP local setup aur 10–15 din paper pilot

**Mode: Paper only.** Is guide mein koi real CoinDCX order, deposit ya withdrawal nahi hai. GitHub tests ka pass hona aapke PC ki actual installation ya profit ka proof nahi hai.

## 1. Software aur repository

- PHP CLI 8.3, 64-bit, `mysqli` aur `curl` extensions.
- MySQL **8.4 LTS**. XAMPP ka MySQL label MariaDB bhi ho sakta hai; MariaDB verified nahi hai. Alag Oracle MySQL service install karein, purane MariaDB data directory aur service ko untouched rakhein. MySQL 8.0 end-of-life hai, nayi installation ke liye 8.4 LTS use karein.
- Code ko public Apache web root ke bahar rakhna behtar hai. PowerShell mein ACTS checkout:

```powershell
Set-Location 'E:\xampp\htdocs\ACTS'
git status --short
git pull --ff-only
$php = 'E:\xampp\php\php.exe'
& $php .\scripts\verify-local.php --php-only
```

Agar repository pehle clone ki hai, usi folder mein `git pull --ff-only` use karein. Local changes ho to unhe review kiye bina overwrite na karein. XAMPP dusre drive par hai to PHP path change karein.

## 2. Database

Pehle existing MariaDB ka verified private backup lein; uninstall, overwrite ya data files copy na karein. Oracle MySQL 8.4 LTS ki separate Windows service, loopback 127.0.0.1 aur unused port 3307 (agar free ho) configure karein. Alag data directory zaroori hai. [Official Windows configurator](https://dev.mysql.com/doc/refman/8.4/en/mysql-configurator-workflow-server.html). MySQL 8.4 admin console se fresh, disposable schema `acts_dev` aur dedicated password-protected database account banaiye. Sirf us schema ka access dein. Production data, real trading account, ya DB root ko ACTS app account na banaiye.

Apne private PowerShell process mein connection variables set karein. Password ko chat ya code mein na likhein:

```powershell
$env:ACTS_ENV = 'local'
$env:ACTS_DB_HOST = '127.0.0.1'
$env:ACTS_DB_PORT = '3307'
$env:ACTS_DB_NAME = 'acts_dev'
$env:ACTS_DB_USER = Read-Host 'ACTS database user'
$pwd = Read-Host 'ACTS database password' -AsSecureString
$env:ACTS_DB_PASSWORD = [Net.NetworkCredential]::new('', $pwd).Password
Remove-Variable pwd
```

Actual DB port ya account name alag ho to apni verified values use karein. Ye process variables hain, task scheduler mein automatically persist nahi honge.

```powershell
& $php .\scripts\verify-local.php --connection-only
# Output mein 8.4, selected port, acts_dev aur separate data directory verify karein.
# Wrong engine/port, MariaDB directory ya error par yahin ruk jaayein.
& $php .\private\migration\run.php
& $php .\private\migration\run.php
& $php .\scripts\verify-local.php
& $php .\tests\unit.php
```

Second migration run mein already current hona chahiye. Error, partial migration ya checksum mismatch par ruk jaayein; history delete ya old SQL edit na karein. Existing demo database ho to migration se pehle private backup check karein.

## 3. Local login aur web server

Apne personal demo admin account ko CLI se provision karein. Unique 12–72 byte demo password use karein, real account password nahi.

```powershell
$demo = Read-Host 'Local ACTS demo password' -AsSecureString
[Net.NetworkCredential]::new('', $demo).Password | & $php .\scripts\create-demo-user.php demo-admin@example.invalid 'ACTS Personal' admin
Remove-Variable demo

& $php -S 127.0.0.1:8080 -t httpdocs
```

Browser: http://127.0.0.1:8080/account.php

Agar ACTS XAMPP htdocs mein hai, Apache ko stop rakhein ya Apache configuration se checkout ke private/, sql/, .git aur docs ko expose hone se rokein. PHP development server loopback-only hai. Apna folder Apache Internet/LAN par expose na karein; web root sirf `httpdocs` hona chahiye. GitHub repository se passwords/API keys share nahi hote.

## 4. Pehla local verification

Login ke baad Admin Status → Setup check, Developer Dashboard aur Live Trading OFF dekhein.

1. PHP/MySQL aur migrations verified.
2. Live Trading ON locked hai.
3. Emergency Stop initially paused hai.
4. Public CoinDCX catalog aur latest completed candle check karein. API key ki zaroorat nahi.

Dusre PowerShell terminal mein same private ACTS environment set karke:
```powershell
& $php .\scripts\market-data.php markets
& $php .\scripts\market-worker.php
& $php .\scripts\check-market-feed.php
```

Koi default hardcoded coin nahi. Saved active paper plans, open holdings aur pending orders ke pairs database se aayenge. Public catalog se verify kiye extra pairs `ACTS_MARKET_PAIRS` mein set kar sakte hain (combined maximum four). Khali list ya chaar se zyada pairs par worker rukega. Feed missing/stale ho to demo order mat chalayein.

## 5. Paper orders test

- Admin → Strategy Builder: version create/approve. Automatic plan ke liye explicitly auto-enabled version chunein.
- User settings: strategy enable aur apna fictional order limit select.
- Paper Emergency Stop: review ke baad hi `RESUME PAPER` type karein; live on nahi hoga.
- Fixed-price paper demo ya priced INR/USDT simulator mein small fictional order test karein.
- Wallet Health, order history, P&L aur alerts check karein.
- Automatic paper settings mein apne pair/strategy ka plan opt in karein. Plan ID note karein.
- Pehle `php scripts/check-paper-plans.php` read-only dry run; phir actual cycle.
- Demo automation ka flag `ACTS_ENABLE_PAPER_AUTOMATION=1` sirf intended local paper process mein set ho. Ek cycle run karne ka example:

```powershell
& $php .\scripts\paper-cycle.php --sync-only
# Replace 12 with your actual opted-in demo plan ID.
& $php .\scripts\paper-cycle.php --run-paper 12
```

Fresh market, approval, limits, wallet reconciliation aur Emergency Stop checks sab pass honge tabhi fictional fill ho sakti hai. NO TRADE normal safe result hai.

## 6. 10–15 din scheduler

Task Scheduler installer ka default preview sirf configuration dikhata hai. Scheduler ke Windows user environment mein actual local variables securely set karein, aur ensure karein ki scheduled task ko same variables mil rahe hon. Secrets ko task arguments ya logs mein na dalein.

```powershell
.\scripts\install-paper-scheduler.ps1 -PhpPath $php -Hours 240
# Preview dekh kar sirf sync task register:
.\scripts\install-paper-scheduler.ps1 -PhpPath $php -Hours 240 -Register
```

15 din ke liye `-Hours 360`. Demo plans ke liye alag explicit `-PlanIds 12` (example ID badlein), local paper flag aur approved opt-in zaroori hain. Existing task overwrite nahi hota: Task Scheduler mein uski state review karein. PC awake, user signed in aur MySQL running hona chahiye. Task ko disable karke rok sakte hain; Emergency Stop paper entries rokta hai.

Daily Admin Status → Paper Pilot Evidence, Paper Dashboard → Daily Paper Activity, Wallet Health, Decision History check karein. Full UTC day report mein missing minutes aur incomplete cycles ko record karein. Actual test **10–15 din** ka ho; synthetic 24-hour CI real uptime ka proof nahi hai.

Agar cycle interrupted ho:
```powershell
& $php .\scripts\review-paper-cycle.php
```
Paper pause rakhein, affected wallet/order history review karein; blindly retry na karein. Review ke baad documented acknowledgement process use karein.

## 7. Backup aur separate live readiness

Private local backup preview: `php scripts/backup-local.php`. Actual backup ke liye trusted MySQL 8 `mysqldump` path aur verified local config chahiye. Backup outside checkout rakhein; kabhi GitHub par push mat karein. Restore rehearsal alag disposable database mein karein.

OpenRouter Free advisor optional hai; API key personal environment mein rakhein, chat mein nahi. Ollama required nahi.

CoinDCX private account connection test optional hai. Paper testing public data se chalti hai, isliye account keys abhi required nahi hain. Real API credentials trading-capable ho sakte hain; IP binding verify karein, keys publicly share na karein. [CoinDCX security update](https://coindcx.com/blog/announcements/mandatory-security-update-for-coindcx-api-traders).

Live Trading ON is build mein locked hai. Actual order adapter, precision/fees, unknown-order reconciliation aur live release review ke bina real trading start na karein. Demo profit future profit ki guarantee nahi hai.


## Windows setup helper (optional, safer guided steps)

Latest checkout mein `scripts/setup-local-windows.ps1` available hai. Default
preview koi install, database change, market connection ya task registration
nahi karta. PC par PowerShell se:

```powershell
.\scripts\setup-local-windows.ps1
.\scripts\setup-local-windows.ps1 -Mode BackupMariaDB
```

Backup command pehle MariaDB version, port aur XAMPP data directory match karta
hai. Password native prompt mein hi enter karein; write requests temporarily
block ho sakti hain. Backup private Windows user folder mein banta hai, SHA256
output sambhal kar rakhein; dump ya password share na karein. Checksum match
restore proof nahi hai. MySQL 8.4 LTS separately install/configure karna manual
hai; XAMPP MariaDB uninstall, update ya replace na karein.

MySQL ke ACTS dedicated account/password environment variables set karne ke baad,
apni actual new MySQL data directory specify karke preview connection verify karein:

```powershell
.\scripts\setup-local-windows.ps1 -Mode VerifyMySQL -ExpectedMySQLDataDir 'E:\MySQL84\data'
```

Path example hai; actual MySQL configurator ka directory use karein. Existing
ACTS schema ko initialize sirf backup file aur uske recorded hash ke saath:

```powershell
.\scripts\setup-local-windows.ps1 -Mode InitializeACTS -ExpectedMySQLDataDir 'E:\MySQL84\data' -BackupFile '<private-sql-file>' -BackupSha256 '<recorded-sha256>' -ConfirmInitialize 'INITIALIZE ACTS'
```

Wrong engine, port, data directory, missing backup, checksum mismatch ya missing
explicit confirmation par migration nahi chalegi. Helper actual Windows service
install nahi karta, secrets store nahi karta, jobs start nahi karta. GitHub
Windows preview/safety tests aur disposable MySQL database tests actual aapke PC
par backup/installation/restore ka proof nahi hain. Live trading OFF.
