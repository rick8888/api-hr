# Reste à faire — SIRH Afrique / RDC

> Mis à jour le 14 décembre 2026 : phase 1 close (commits `d658a31` / `b15f905`), phase 2 en cours (2.1 à 2.4, 2.6 et 2.7 livrés ; reste 2.5).
> Détail de l'audit et de la feuille de route : [`AUDIT_SIRH_2026-12-14.md`](AUDIT_SIRH_2026-12-14.md).

## 1. Clôture de la phase 1

| # | Sujet | Détail | Qui |
|---|---|---|---|
| 1.1 | **Validation juridique RDC** | Faire valider par un cabinet local tous les paramètres marqués `[À VALIDER]` : barème IPR et ordre plafond 30 % / réduction pour charges de famille, IERE 25 %, assiettes CNSS du logement et du transport, INPP selon l'effectif, préavis (14 j + 7 j par an), congé annuel (12 j + 1 j par 5 ans), règle « salaire de référence le plus favorable au salarié » du décompte final. | Métier / cabinet |
| 1.2 | Retrait des mentions `[À VALIDER]` | Une fois la validation obtenue : mettre à jour `database/data/legal-taxes.json`, `database/data/termination-rules.json`, `DrcTaxSeeder`, et la note de règles affichée en pied du PDF de solde de tout compte. | Dev |
| 1.3 | **Vérification dans le navigateur** | Parcourir : Paie → Taux de change, Lots de paiement, Décomptes finaux ; fiche salarié → onglet Fiscalité & paiement ; création d'un salarié (étape 2) ; téléchargement des PDF (bulletin bi-devise, solde de tout compte). | Métier + Dev |
| 1.4 | Supprimer les maquettes | `src/pages/EmployeeShow.vue` et `src/pages/EditEmployee.vue` (front) ne sont plus routés (redirection vers `/employees/view/:id`) : à supprimer après accord. | Dev |
| 1.5 | **Formats bancaires réels** | Remplacer l'export CSV générique des lots de paiement par les formats Rawbank, Equity BCDC, TMB et les fichiers B2C M-Pesa / Orange Money / Airtel Money (obtenir les spécifications auprès des banques et opérateurs). | Dev + partenaires |
| 1.6 | **Mise en production** | `php artisan migrate` sur le serveur. Avant d'activer l'auth par cookie (`SANCTUM_SPA_COOKIE=true`, `VITE_AUTH_MODE=cookie`) : configurer `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS` explicites et `CORS_SUPPORTS_CREDENTIALS=true`. | Dev / ops |
| 1.7 | Taux de change officiels | Aujourd'hui saisis à la main (taux plateforme ou société). Prévoir une alimentation quotidienne du taux BCC. | Dev |

## 2. Phase 2 (3 à 6 mois) : « Différenciation »

Ordre de réalisation proposé (valeur client d'abord) :

| # | Sujet | Contenu attendu | Statut |
|---|---|---|---|
| 2.1 | **Export comptable SYSCOHADA** | Journal de salaires équilibré : 661x/662x (national / non national), 663x indemnités forfaitaires, 664x charges sociales, 641x taxes (INPP, ONEM, IERE), 421 avances, 422 nets par matricule, 4311 CNSS, 4380 INPP/ONEM, 4421 IERE, 4472 IPR. Plan dans `database/data/accounting-plans.json`, surchargeable par société (`settings.accounting`). API `GET /payroll/accounting-export` (+ `/csv`), écran Paie → Export comptable. **Reste** : faire valider le plan par un expert-comptable `[À VALIDER]`, écran de paramétrage des comptes par société, formats d’import Sage / Tompro / Odoo. | ✅ Livré (v1) |
| 2.2 | **Clôture de période et rappels rétroactifs** | Clôture d'un mois (bulletins tous validés / payés, totaux figés), blocage du recalcul, de l'annulation et de la suppression (paiement toujours permis), réouverture motivée et tracée. Rappel : recalcul d'un bulletin validé, écart par rubrique, injection `RAPPEL_AAAAMM` (imposable, cible GROSS) / `RAPPEL_NI_AAAAMM` (non imposable, cible NET) dans une période ouverte, trop-perçu en retenue, déduction des rappels déjà appliqués, annulation. API `payroll/period-closures` et `payroll/retro-adjustments`, écran Paie → Clôtures & rappels. **Reste** : faire valider la règle fiscale du rappel `[À VALIDER]` (imposition dans le mois de versement, sans reliquidation de l'IPR d'origine), rappels collectifs (augmentation générale sur toute la société), mention du rappel dans les déclarations CNSS / IPR du mois. | ✅ Livré (v1) |
| 2.3 | **Simulateur brut ↔ net** | Simulation sur hypothèse par le vrai moteur (salarié fictif dans une transaction annulée : rubriques, cotisations, IPR, IERE, éléments variables globaux et taux de change réels de la société). Brut → net et net → brut (méthode de la sécante, en CDF ou USD), personnes à charge, ancienneté, expatrié, primes au choix ; net, détail des retenues et coût employeur. API `GET payroll/simulator/components`, `POST payroll/simulator` ; écran Paie → Simulateur brut ↔ net. **Reste** : export PDF de la simulation (proposition d'embauche), comparaison de plusieurs scénarios côte à côte. L'ancien écran « Simulateur de paie » (aperçu d'un salarié existant) est conservé. | ✅ Livré (v1) |
| 2.4 | **Récapitulatifs annuels** | Livre de paie annuel (bulletins validés / payés) par salarié et par mois : brut, imposable, chaque retenue (CNSS, IPR…), net, chaque charge patronale (CNSS, INPP, ONEM, IERE), coût employeur ; alertes (bulletins non validés, mois non clôturés). CSV et attestation annuelle de rémunérations et de retenues par salarié (PDF). API `payroll/annual-summary` (+ `/csv`, `/employees/{id}/certificate`), écran Paie → Récapitulatifs annuels. **Reste** : modèle officiel de déclaration annuelle DGI / CNSS `[À VALIDER]` avec l'administration, envoi de l'attestation dans le libre-service salarié. | ✅ Livré (v1) |
| 2.5 | Intégration des pointeuses ZKTeco | Import des pointages (push SDK / fichier), rapprochement avec les shifts. | À faire |
| 2.6 | PWA hors-ligne du libre-service | **Fait (étapes A à D)**. A et B : application installable, pages chargées à la demande, session conservée sans réseau, cache des lectures du libre-service, bandeau « hors connexion ». C : pointages (arrivée, départ, pauses) et nouvelles demandes de congé faits sans réseau gardés sur le téléphone puis envoyés automatiquement au retour du réseau, sans doublon (identifiant d'événement + en-tête `Idempotency-Key`) ; heure du pointage = heure du téléphone recalée sur celle du serveur ; refus au-delà de **72 h** (réglable par société : `settings.attendance.offline_max_delay_hours`) ou si la période de paie est clôturée (→ demande de régularisation) ; refus affichés à l'agent. D : **code PIN** de 4 à 6 chiffres obligatoire pour salariés et managers, qui chiffre (AES-GCM) cache et file sur le téléphone ; verrouillage après 5 min en arrière-plan ; données effacées après 5 erreurs ; **3 derniers bulletins PDF** préchargés ; **GPS** enregistré à chaque pointage ; pointage marqué « à vérifier » (hors-ligne, sans GPS, GPS imprécis > 150 m, hors zone du site, horloge du téléphone décalée > 10 min) avec filtre, lien carte et bouton « marquer vérifié » côté RH ; coordonnées + rayon de zone dans la fiche site ; managers inclus (bouton de pointage, cache, PIN). **Reste** : test sur téléphone réel (installation, mode avion, pointage hors-ligne puis retour réseau, PIN) ; `php artisan migrate` en production ; saisir les coordonnées des sites ; informer les salariés de la collecte GPS (déclaration / mention d'information à faire valider par le juriste). | ✅ Livré (v1) |
| 2.7 | Qualité front | **Fait (v2)** : ESLint (`npm run lint`, 0 erreur) ; Vitest (`npm test`, 47 tests) ; **Playwright** (`npm run test:e2e`, API simulée, Chromium mobile) : parcours salarié PIN → pointage hors-ligne → envoi au retour du réseau → verrouillage, et compte RH sans PIN ; **CI GitHub Actions** dans les deux dépôts (API : `php artisan test` sur SQLite ; front : lint, tests, build, Playwright, traces en cas d'échec) ; `EmployeeView.vue` 2 220 → 1 478 lignes (onglets Historique, Présences, Congés extraits, formatage partagé) ; `NewEmployee.vue` 1 331 → 621 lignes (étapes 1 et 2 extraites, état partagé par provide/inject). **Reste** : 15 avertissements de lint (code mort) ; `Entreprise.vue` (2 614 lignes) est une maquette à données en dur, sans appel API ni lien dans les menus : à supprimer plutôt qu'à découper (accord demandé) ; premier passage de la CI à vérifier sur GitHub. | ✅ Livré (v2) |

## 3. Phase 3 (6 à 12 mois) : « Plateforme Afrique »

- Packs pays gérés en interface (cotisations, barèmes, règles de rupture, congés).
- i18n anglais et portugais (Angola, Mozambique).
- Zones CEMAC et UEMOA (Cameroun, Gabon, Congo, Sénégal, Côte d'Ivoire…).
- API ouverte et connecteurs bancaires.
- Tableaux de bord RH : turnover, masse salariale, coût par site.

## 4. Points de vigilance connus

- Toute nouvelle règle légale RDC doit porter la mention `[À VALIDER]` tant qu'elle n'est pas confirmée.
- Convention des montants : base contractuelle en devise du contrat ; `default_value` des composants et modificateurs en devise fiscale du pays.
- Les bulletins sont supprimés logiquement (`SoftDeletes`) : un recalcul complet d'une période passe par un `forceDelete`.
- Les données démo RDC (`DemoRdcSeeder`) sont régénérables en local ; les taux de change démo sont indicatifs (source « DEMO »).
