<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require __DIR__.'/../private/services/priced_paper.php';
require __DIR__.'/../private/services/priced_wallet_funding.php';
require __DIR__.'/../private/services/paper_dashboard.php';
function config_expect(bool $ok,string $label): void { if (!$ok) { fwrite(STDERR,$label.PHP_EOL);exit(1); } echo 'PASS: '.$label.PHP_EOL; }
$opening=4321;
$wallet=['wallet_id'=>9,'user'=>7,'pair'=>'I-BTC_INR','wallet_created_at'=>1800000000,
    'receipt_wallet_id'=>9,'receipt_user'=>7,'receipt_status'=>1,'receipt_pair'=>'I-BTC_INR','receipt_quote'=>'INR',
    'opening_minor'=>$opening,'receipt_created_at'=>1800000000,'receipt_sha256'=>acts_priced_funding_digest(7,9,'I-BTC_INR','INR',$opening,1800000000)];
config_expect(acts_priced_wallet_opening($wallet)===$opening,'Receipt principal independent of later policy');
config_expect(acts_priced_wallet_opening(array_replace($wallet,['opening_minor'=>1000000]))===null,'Changed amount fails closed');
config_expect(acts_priced_wallet_opening(array_replace($wallet,['receipt_user'=>8]))===null,'Changed owner fails closed');
config_expect(acts_priced_wallet_opening(array_replace($wallet,['receipt_wallet_id'=>null]))===null,'Partial receipt fails closed');
$legacy=array_replace($wallet,array_fill_keys(['receipt_wallet_id','receipt_user','receipt_status','receipt_pair','receipt_quote','opening_minor','receipt_created_at','receipt_sha256'],null));
config_expect(acts_priced_wallet_opening($legacy)===1000000,'Explicit old compatibility arithmetic only');
config_expect(acts_priced_funding_ceiling('BTC')===null&&acts_priced_funding_ceiling('USDT')===100000,'Only supported quote safety ceilings');
config_expect(!PricedFundingSettingStat(null,7,'INR',0),'Funding config cannot be disabled to bypass a user setting');
if (($argv[1]??'')!=='--db') { exit(0); }
if (getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
$db=acts_app_db();
$owner=UserNew($db,['email'=>'fund-config@example.invalid','display_name'=>'Funding config fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE strategy_key='DEMO_PAPER' AND version=1"))[0];
$session=['acts_user_id'=>$owner];
config_expect($owner>0&&$admin>0&&$strategy>0&&acts_priced_funding_current($db,$owner,'INR')===1000000,'DB default, new isolated account');
config_expect(acts_strategy_action($db,$session,'enable',$strategy,'12.00'),'Enable paper test strategy');
config_expect(!acts_priced_funding_save($db,[],'INR',50000)&&!acts_priced_funding_save($db,$session,'INR',1000001)&&
    !acts_priced_funding_save($db,$session,'INR','1.500'),'Invalid or unauthenticated settings rejected');
config_expect(acts_priced_funding_save($db,$session,'INR',50000)&&acts_priced_funding_current($db,$owner,'USDT')===100000&&
    acts_priced_funding_current($db,$admin,'INR')===1000000,'Future funding owner- and quote-scoped');
$pairs=['I-FUNDA_INR','I-FUNDB_INR','I-FUNDC_INR'];
$catalog=[];foreach ($pairs as $i=>$pair) { $catalog[]=['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'FUND'.chr(65+$i),'base_currency_short_name'=>'INR']; }
$now=1800000000000;
$src=static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[['time'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1']];
$key=static fn(int $n):string=>str_pad(dechex($n),32,'0',STR_PAD_LEFT);
$trade=static fn(string $pair,int $n,string $side='buy'):array=>acts_priced_paper_trade($db,$session,$strategy,$pair,1,$key($n),$side,$src,$now);
config_expect(RiskControlStat($db,1,$admin,0)&&!acts_priced_funding_save($db,$session,'INR',60000),'Configuration cannot change while paper open');
config_expect($trade($pairs[0],1)['filled']&&acts_priced_wallet_opening(PricedWallet($db,$owner,$pairs[0]))===50000,'Real priced paper entry uses DB setting');
$first=PricedWallet($db,$owner,$pairs[0]);
config_expect(RiskControlStat($db,0,$admin,1)&&acts_priced_funding_save($db,$session,'INR',65000)&&
    PricedWallet($db,$owner,$pairs[0])===$first,'Paused change does not alter existing wallet or receipt');
config_expect(RiskControlStat($db,1,$admin,0)&&$trade($pairs[1],2)['filled']&&
    acts_priced_wallet_opening(PricedWallet($db,$owner,$pairs[1]))===65000,'Next new pair uses changed setting');
config_expect($trade($pairs[0],3,'sell')['filled']&&acts_priced_wallet_opening(PricedWallet($db,$owner,$pairs[0]))===50000&&
    acts_account_paper_risk($db,$owner,'INR')!==null,'Existing lot exits and risk reconciliation use old immutable opening');
$report=acts_priced_funding_report($db,$owner);
$dash=acts_paper_dashboard($db,$session);
config_expect($report['state']==='RECORDED_AND_RECONCILED'&&array_column($report['wallets'],'opening_minor')===[50000,65000]&&
    array_column($dash['groups']['INR'],'opening_minor')===[50000,65000]&&!$dash['review']&&!$dash['live'],'Funding audit and dashboard agree for mixed principals');
config_expect(RiskControlStat($db,0,$admin,1)&&acts_priced_funding_save($db,$session,'INR',100)&&RiskControlStat($db,1,$admin,0),'Low valid future setting accepted while paused');
config_expect(!$trade($pairs[2],4)['filled']&&PricedWallet($db,$owner,$pairs[2])===null,'Inadequate prospective capital rolls back new wallet and receipt');
config_expect($trade($pairs[1],5,'sell')['filled'],'Existing exit unaffected by reduced future capital');
config_expect(RiskControlStat($db,0,$admin,1),'Restored paper pause; Live never enabled');
mysqli_close($db);
