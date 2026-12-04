# ADR-0005 – Gelden via PSP-platformmodel

**Status:** Voorgesteld · 2026-12-04 · *Juridische validatie vereist*

## Context
Het aanhouden van gelden van bezoekers of organisatoren kan een vergunning als betaalinstelling of e-geldinstelling vereisen.

## Beslissing
Online opwaarderingen worden afgerekend op het merchant-/connected account van de organisator bij een PSP met platformfunctionaliteit (Mollie Connect, Stripe Connect of Adyen for Platforms). EventOS ontvangt enkel een application fee en is technisch dienstverlener. Wallet-tegoed is closed-loop (enkel bruikbaar bij die organisator).

## Gevolgen
+ EventOS houdt geen klantgeld aan; minimale PCI-scope.
− Afhankelijkheid van PSP-onboarding (KYC) per tenant vóór go-live.
− Refunds verlopen via het account van de organisator; voldoende saldo vereist.
