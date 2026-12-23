# 11. Order Execution Rules

ये numbered requirements हैं, active settings या trade permission नहीं।

## Rule 117: Order लगाने से पहले सभी आवश्यक Validations करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 118: Duplicate Orders रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 119: Order Quantity और Price Verify करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 120: Exchange की Minimum Quantity और Price Precision जांचना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 121: Order Status Verify करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 122: Partial Fill को सही तरीके से संभालना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 123: Failed Orders को नियंत्रित तरीके से संभालना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 124: अनियंत्रित Order Retry रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 125: Exchange और Local Database का Reconciliation करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_wallet_reconciliation.php; private/services/demo_pnl.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 126: Wallet Balance Update करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_wallet_reconciliation.php; private/services/demo_pnl.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 127: Open Positions की वास्तविक स्थिति Verify करना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_wallet_reconciliation.php; private/services/demo_pnl.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।

## Rule 128: API Error की स्थिति में नए Orders रोकना।
- Status: Existing foundation; completion unverified
- Existing code: `private/services/demo_exchange.php; private/services/demo_fill_reconciliation.php; private/services/live_spot_filter.php`
- बाकी behaviour और applicable execution paths की testing आवश्यक है।
