# 6. Capital Management Rules

ये numbered requirements हैं, active settings या trade permission नहीं।

## Rule 059: उपलब्ध Wallet Balance की जांच करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_wallet_reconciliation.php; private/services/demo_pnl.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 060: पूरे Capital को एक Trade में नहीं लगाना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 061: Capital Allocation निर्धारित करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 062: Emergency Capital Reserve निर्धारित करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 063: Trading Fees को Calculation में शामिल करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_wallet_reconciliation.php; private/services/demo_pnl.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 064: Spread और Slippage की जांच करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 065: Unrealized और Realized P&L अलग रखना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_wallet_reconciliation.php; private/services/demo_pnl.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 066: प्रत्येक Asset की Maximum Allocation निर्धारित करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 067: Loss Recovery के लिए अनियंत्रित Position Size नहीं बढ़ाना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 068: बिना सत्यापित Strategy के Martingale का उपयोग नहीं करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।
