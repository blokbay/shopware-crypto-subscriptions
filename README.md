# Blokbay Crypto Subscriptions – Decentralized USDT & USDC Payments for Shopware 6

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

**All Blokbay crypto payment plugins and guides: https://blokbay.com/crypto-payment-gateway#plugins**

Sell weekly, monthly or yearly plans paid in crypto (USDT, USDC, ETH, BTC, SOL). Every payment goes from the customer straight to your
own wallet: Blokbay never holds the funds, 1% of each payment is withheld automatically, no fixed costs, no documents to send.

Crypto wallets cannot be charged automatically and this extension never tries to. Every renewal is a payment link:

1. A few days before the due date a renewal order is created (same product, quantity and price as at sign-up, no shipping cost) and the
   customer receives an email with a "Pay now" button.
2. "Pay now" always opens a valid Blokbay payment page: the open payment while it is valid, otherwise a new one.
3. When the payment is confirmed (signed webhook of the Blokbay crypto payment method) the renewal order is paid and the subscription
   runs for one more period, counted from the old due date.
4. Unpaid renewals: reminders on the days you choose, suspension after the grace period, expiry later (the renewal order is cancelled).
   A suspended customer can pay at any time and is reactivated at once.

Requires the extension **Blokbay crypto payments** (BlokbayPayment 1.2 or later) with its keys and its webhook URL: nothing else to set up
in Blokbay. Shopware 6.7.

## Setup
1. Install and set up Blokbay crypto payments (keys, webhook URL `https://YOUR-SHOP/api/_action/blokbay/webhook`).
2. Install and activate this extension. Settings: days before the due date for the payment link (3), reminders ("0, 3"), grace period (7),
   expiry (14).
3. Open a product, tab Specifications > Custom fields > "Crypto subscription": choose the billing period and, if you want, the number of
   payments (empty = until cancelled).
4. Make sure the scheduled tasks of Shopware run (the renewal check runs every hour). `bin/console blokbay:subscriptions:run` runs it at once.

A cart with a subscription needs a customer account (not a guest) and the crypto payment method. Customers see and cancel their
subscriptions in their account ("Crypto subscriptions"); a cancelled subscription stays active until the end of the paid period. The list
of all subscriptions, with "Send payment link now" and "Cancel", is in Orders > Crypto subscriptions. Emails use the language of the
customer (16 languages).

You remain the seller: you are responsible for your shop, your products and your obligations towards your customers.

---

# Blokbay Krypto-Abonnements für Shopware 6 (Deutsch)

Wöchentliche, monatliche oder jährliche Abos, bezahlt mit Krypto (USDT, USDC, ETH, BTC, SOL), direkt in Ihr eigenes Wallet: Blokbay
verwahrt nie Gelder, 1 % pro Zahlung, keine Fixkosten, keine Dokumente. Nichts wird automatisch abgebucht: Für jede Verlängerung wird eine
Bestellung angelegt und der Kunde erhält per E-Mail einen Link „Jetzt bezahlen“, der immer eine gültige Blokbay-Zahlungsseite öffnet.
Erinnerungen, Kulanzzeit, Sperre und Ablauf sind einstellbar. Benötigt die Erweiterung „Blokbay Krypto-Zahlungen“ (gleiche Schlüssel und
Webhook-URL). Einstellungen am Produkt unter Zusatzfelder > „Crypto subscription“, Übersicht unter Bestellungen > Crypto subscriptions.

## Test mode

In the Blokbay dashboard ([Payments on your site](https://blokbay.com/dashboard/gateway)) turn on Test mode. It is off by default and turns off on its own after 24 hours. While it is on, the payments your site creates are test payments: the payment page says TEST, shows no address or QR code and has a "Simulate payment" button, which sends your site the usual payment.paid webhook with "test": true. No money moves and no fee is charged.

Warning: while test mode is on, real orders on your site can also be marked as paid without any payment. Turn it off before you go back to real sales.

A real payment of 1 USD with USDC on Polygon or Base also stays available, for a few cents of network fee.
