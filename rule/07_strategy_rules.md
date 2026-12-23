# 7. Strategy Rules

ये numbered requirements हैं, active settings या trade permission नहीं।

## Rule 069: प्रत्येक Strategy के स्पष्ट Entry और Exit Rules होने चाहिए।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/strategy_signal_rule.php; private/services/auto_paper.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 070: Backtesting करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 071: Forward Testing करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_pilot.php; private/services/paper_pilot_report.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 072: Paper Trading Testing करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_pilot.php; private/services/paper_pilot_report.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 073: Walk-Forward Testing करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 074: Out-of-Sample Testing करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 075: Overfitting की जांच करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 076: Look-Ahead Bias रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 077: Strategy का Win Rate जांचना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 078: Profit Factor जांचना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 079: Maximum Drawdown जांचना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 080: Expected Return और वास्तविक Costs की जांच करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 081: Market Regime के अनुसार Strategy की उपयुक्तता जांचना।
- Status: Pending
- Development, tests और applicable DB settings अभी बाकी हैं।

## Rule 082: असफल Strategy को Disable करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/strategy_signal_rule.php; private/services/auto_paper.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 083: Strategy में बदलाव के बाद दोबारा Testing करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/backtest.php; private/services/advanced_backtest.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।
