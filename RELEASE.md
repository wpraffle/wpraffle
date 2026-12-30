# WPRaffle 1.4.7

Security and bug-fix release.

- Sold-out auto-draw raffles are now drawn on their draw date. Any already past their date will be drawn, and winners emailed, on the first cron run after updating.
- Relisting is refused while entries are undrawn or unrefunded; previous rounds are archived.
- Automatic refunds now ask the payment gateway to return the money. Check earlier automatic refunds in your gateway.
- Tickets are held during checkout, including block checkout. Cash on delivery orders receive tickets when completed.
- Fixed referral replay, geo-restriction bypass, self-service data deletion, CSV formula injection and raffle deletion checks.
- Removed settings that had no effect, the public referral endpoints and direct purchase without WooCommerce.
