# 10. AI Trading Rules

ये numbered requirements हैं, active settings या trade permission नहीं।

## Rule 106: AI Decision और Rule-Based Decision अलग-अलग तैयार करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/openrouter_review.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 107: दोनों Decisions का स्वतंत्र विश्लेषण करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/openrouter_review.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 108: AI Confidence Score की विश्वसनीयता जांचना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 109: AI के Decision का कारण रिकॉर्ड करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/openrouter_review.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 110: AI को Risk Rules Override करने की अनुमति नहीं देना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 111: AI को बिना Approval Strategy बदलने की अनुमति नहीं देना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/openrouter_review.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 112: पुराने और गलत Market Data पर Trade रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 113: अनिश्चित Decision होने पर NO TRADE करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/paper_risk_rules.php; private/services/risk.php; private/services/auto_feed_gate.php; private/services/paper_policy.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 114: AI Model की Performance नियमित रूप से जांचना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 115: AI Model Drift की जांच करना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 116: AI Learning के बाद Strategy का पुनः परीक्षण करना।
- Status: Manual review
- Human review; AI खुद strategy नहीं बदलेगा।
