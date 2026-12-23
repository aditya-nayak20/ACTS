# 12. Trading Safety Rules

ये numbered requirements हैं, active settings या trade permission नहीं।

## Rule 129: Paper Trading Default Mode रखना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 130: Live Trading Default Disabled रखना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 131: Live Trading के लिए Human Approval लेना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/live_readiness.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 132: Emergency Kill Switch रखना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 133: Exchange Connection की जांच करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 134: Market Data Freshness की जांच करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 135: API Failure होने पर Fail-Closed लागू करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 136: Unauthorized Trading रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 137: सभी Decisions का Audit Log रखना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_daily.php; private/services/system_audit.php; private/services/strategy_comparison.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 138: Risk Limits में Unauthorized Changes रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 139: System Restart के बाद खुली Positions Verify करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 140: Protective Exit को अनावश्यक रूप से Block नहीं करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।
