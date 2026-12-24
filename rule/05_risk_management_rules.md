# 5. Risk Management Rules

ये numbered requirements हैं, active settings या trade permission नहीं।

## Rule 045: प्रत्येक Trade का Maximum Risk निर्धारित करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 046: Daily Loss Limit निर्धारित करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 047: Weekly Loss Limit निर्धारित करना।
- Status: Existing foundation; local fixed/price-based paper execution guard and DB settings.
- Existing code: `private/services/account_paper_risk.php; private/services/paper_risk_rules.php`
- External exchange demo/live enforcement and actual account verification remain pending.

## Rule 048: Monthly Loss Limit निर्धारित करना।
- Status: Existing foundation; local fixed/price-based paper execution guard and DB settings.
- Existing code: `private/services/account_paper_risk.php; private/services/paper_risk_rules.php`
- External exchange demo/live enforcement and actual account verification remain pending.

## Rule 049: Maximum Drawdown Limit निर्धारित करना।
- Status: Preview only
- Existing code: `private/services/paper_drawdown.php; private/models/paper_equity_snapshot.php`
- Saved local paper equity samples and adjustable monitoring threshold; continuous sampling, external demo and entry enforcement remain pending.

## Rule 050: Position Size की गणना करना।
- Status: Preview only
- Existing code: `private/services/paper_position_plan.php; private/services/paper_risk_rules.php`
- Database-driven hypothetical sizing and fees; actual executor enforcement remains pending.

## Rule 051: Maximum Open Trades की सीमा रखना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 052: Maximum Capital Exposure निर्धारित करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 053: Correlated Assets के संयुक्त Risk की जांच करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 054: Leverage Risk की जांच करना।
- Status: Spot mode में लागू नहीं
- Futures/margin-only requirement; spot में activate न करें।

## Rule 055: Liquidation Risk की जांच करना।
- Status: Spot mode में लागू नहीं
- Futures/margin-only requirement; spot में activate न करें।

## Rule 056: Risk Limit पूरी होने पर नए Trades रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 057: Risk Manager की अनुमति के बिना नया Trade नहीं करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 058: Risk Management हमेशा सक्रिय रखना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।
