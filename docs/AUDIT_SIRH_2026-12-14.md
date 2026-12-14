# Audit SIRH — Objectif « référence Afrique / RDC »

*Date : 14 décembre 2026. Périmètre : backend Laravel (`C:\laragon\www\HR`) et frontend Vue 3 (`C:\laragon\www\front-bravo`) : architecture, moteurs de paie et fiscaux, paramétrage RDC, exports déclaratifs, multi-tenant, interface et tests. Le frontend est traité en section 6.*

---

## 1. Points forts

| Atout | Pourquoi c'est un avantage concurrentiel |
|---|---|
| **Architecture en couches** (Domain / Application / Engines) et `FormulaEngine` sans `eval` | Bonne base pour un produit multi-pays : un nouveau pays s'ajoute par paramétrage, sans toucher au code. |
| **Pipeline de paie explicite** (BASE → BRUT → IMPOSABLE → NET) avec `rule_snapshot` et `trace` | Chaque ligne de bulletin est justifiable, ce qui compte face à un inspecteur CNSS ou DGI. |
| **Taux et barèmes datés** (`effective_from` / `effective_to`) sur `legal_taxes` et `company_taxes` | Les lois de finances successives sont déjà supportées. |
| **Exports officiels** : DMFP CNSS RDC, annexe IPR DGI, BDS CNSS Maroc, IR XML Maroc, pré-établi AFFE, workflow de déclaration (paiements, événements) | Rare chez les acteurs locaux. C'est le différenciateur principal. |
| **Couverture RH large** : présence, pauses, régularisations, congés, récupérations, notes de frais, prêts, documents, recrutement, onboarding/offboarding, période d'essai, évaluations, formation, équipements, chat | Le périmètre fonctionnel est déjà au niveau d'un SIRH complet. |
| **Pointage par WhatsApp** | Très adapté au terrain africain (connectivité faible, smartphones bas de gamme). Argument commercial fort. |

---

## 2. Lacunes critiques pour la RDC (priorité haute)

1. **Pas de paie bi-devise USD/CDF.** En RDC, la majorité des contrats sont libellés en USD, alors que l'IPR et la CNSS se déclarent en CDF au taux BCC du mois. Aucun taux de change n'existe dans le code.
   → Créer une table `exchange_rates` (source, date, taux), distinguer devise de contrat et devise de déclaration, et tracer la conversion dans le `rule_snapshot`. **Bloquant pour la commercialisation en RDC.**

2. **IPR sans charges de famille.** L'IPR RDC est réduit de 2 % par personne à charge, dans une limite de 9. Le modèle `Employee` n'a ni conjoint, ni enfants, ni personnes à charge.
   → Ajouter un module « situation familiale » (ayants droit, pièces justificatives, dates) et permettre au `TaxEngine` d'appliquer une réduction après le barème. Ce module sert aussi pour les allocations familiales.

3. **Assiettes trop simplistes.** Toutes les cotisations RDC sont calculées sur `BASE_GROSS`, et un composant n'a qu'un seul drapeau, `is_taxable`. Or chaque élément de salaire doit savoir s'il est soumis à la CNSS, à l'IPR, à l'INPP et à l'ONEM, séparément. Cas typique : logement et transport exonérés sous plafond (logement limité à 30 % du salaire de base).
   → Mettre en place une matrice d'assujettissement par composant et par taxe, avec des plafonds d'exonération exprimés en formule.

4. **Taux INPP indépendant de l'effectif.** Il est fixé à 2 %, alors que le seeder lui-même indique 3 %, 2 % ou 1 % selon la tranche d'effectif.
   → Faire lire l'effectif de l'entreprise au calcul : variable `HEADCOUNT` dans les formules, ou taux par tranche.

5. **IERE absent.** La contribution employeur sur les rémunérations des expatriés n'est pas modélisée.
   → Ajouter le statut expatrié/national et la nationalité sur la fiche salarié.

6. **Taux RDC marqués « [À VALIDER] ».** Les profils fiscaux RDC sont eux-mêmes étiquetés provisoires dans `DrcTaxSeeder`.
   → Avant toute mise en production, les faire valider par un cabinet local et les versionner avec la référence du texte (loi de finances, arrêté).

7. **Pas de SMIG ni de contrôle de conformité légale.**
   → Ajouter une alerte si un salaire est inférieur au SMIG, ainsi que des contrôles sur les plafonds d'heures supplémentaires et les majorations légales du Code du travail.

> ⚠️ Les chiffres réglementaires cités ici (réduction de 2 % par personne à charge, exonération logement à 30 %, IERE) doivent être validés par un fiscaliste RDC : ils évoluent avec chaque loi de finances.

---

## 3. Lacunes fonctionnelles vis-à-vis d'un concurrent établi (ex. Socium RH)

| Domaine | Manque | Priorité |
|---|---|---|
| **Fin de contrat** | Pas de décompte final : préavis, indemnité de licenciement, congés non pris, certificat de travail. Le module offboarding gère seulement des tâches. | Haute |
| **Paiement des salaires** | Pas de fichier de virement bancaire (formats Rawbank, Equity BCDC, TMB…) ni de paiement par Mobile Money (M-Pesa, Airtel Money, Orange Money). Essentiel en RDC. | Haute |
| **Clôture de paie** | Le circuit est `draft → validated → paid`, mais il manque la clôture de période, le recalcul rétroactif automatique (rappels sur périodes clôturées) et un journal de paie. | Haute |
| **Comptabilité** | Pas d'écritures comptables exportables vers SYSCOHADA. Très attendu par les DAF de la zone OHADA. | Haute |
| **Documents légaux annuels** | Pas de récapitulatif annuel IPR, de certificats de rémunération ni de bilan social. | Moyenne |
| **Contrats** | Pas de gestion des CDD : alertes de renouvellement et requalification en CDI. | Moyenne |
| **Pointage** | Pas de biométrie, de géorepérage ni d'import depuis les terminaux ZKTeco, très répandus en Afrique. | Moyenne |
| **Mode hors-ligne** | Pas d'appli mobile avec synchronisation différée pour les sites miniers ou éloignés. | Moyenne |
| **Simulation** | Pas de simulateur brut ↔ net (y compris en partant d'un net garanti en USD), très utilisé pour les expatriés et les ONG. | Moyenne |

---

## 4. Passage à l'échelle multi-pays

- **Packs pays.** Aujourd'hui, un pays est un seeder PHP. Il vaudrait mieux un « pack pays » versionné (JSON ou YAML) qui regroupe taxes, barèmes, obligations, jours fériés, SMIG, règles de congés, types de contrats et exports. Il s'importerait depuis une interface super-admin, avec un statut brouillon → validé → publié et le nom du valideur. Un pays pourrait ainsi être ajouté sans redéploiement.
- **Règles du droit du travail par pays.** Les congés légaux (ancienneté, âge), le préavis et les indemnités doivent devenir des règles paramétrables par pays, pas seulement les taxes.
- **Tests de non-régression par pays.** Une batterie de fiches de paie de référence calculées par un expert, vérifiées automatiquement dans la CI. C'est la meilleure garantie commerciale.
- **Internationalisation.** Le frontend a une i18n fr/en, mais le backend n'a aucun dossier `lang` : messages d'erreur, PDF (bulletins, déclarations) et e-mails sont en français en dur. Pour l'Afrique anglophone (Kenya, Nigeria, Ghana) et lusophone (Angola, Mozambique), il faut i18n dès maintenant. En RDC, le swahili et le lingala sont un plus pour le libre-service salarié.
- **Ordre d'expansion suggéré.** RDC → Congo-Brazzaville et Cameroun (CEMAC, XAF) → Côte d'Ivoire et Sénégal (UEMOA, XOF). Les pays d'une même zone monétaire partagent beaucoup de logique.

---

## 5. Dette technique et sécurité

1. **Bug multi-tenant : `employees.matricule` est unique sur toute la base** (`database/migrations/2026_04_25_080200_create_employees_table.php:16`). Deux entreprises ne peuvent donc pas avoir chacune un matricule `EMP001`.
   → Remplacer par une contrainte unique sur `(company_id, matricule)`.
2. **L'isolation entre clients est manuelle.** Chaque service filtre `company_id` lui-même via `TenantCompanyScope`, sans scope global Eloquent. Un seul oubli suffit à exposer les données d'un autre client.
   → Ajouter un trait `BelongsToCompany` avec un scope global, ainsi que des tests d'isolation systématiques.
3. **Données sensibles en clair** : numéro national, numéro CNSS, compte bancaire, salaire.
   → Utiliser les casts `encrypted` de Laravel pour ces champs et journaliser les consultations. La loi congolaise sur le numérique de 2023 et la réglementation des pays UEMOA l'exigeront.
4. **Couverture de tests insuffisante.** Environ 37 fichiers de tests pour 284 routes et plus de 20 domaines.
   → Viser une couverture quasi complète des moteurs (paie, taxes) et des exports.
5. **Arrondis.** Les montants sont des `float` avec `round(…, 2)`. Le CDF ne se paie pas en centimes.
   → Définir des règles d'arrondi par devise et par taxe, et idéalement passer à l'arithmétique décimale (brick/math) pour éviter les écarts sur les totaux déclarés.
6. **Travail non commité.** De nombreux fichiers liés à la conformité sont modifiés ou non suivis par git.
   → Les commiter rapidement.

---

## 6. Frontend (`front-bravo`)

**Stack :** Vue 3 (Composition API), Pinia, Vue Router, Tailwind, Vite 4, Laravel Echo (temps réel). Environ 346 composants `.vue` et 110 000 lignes de code.

### Points forts
- **Organisation par domaine** (`pages/<module>/{composables,services}`), cohérente avec les domaines du backend.
- **i18n en place** (fr/en, découpée par module admin et landing). La base anglophone existe déjà côté interface.
- **Interfaces super-admin pour la fiscalité** (règles, barèmes, assiettes, périodes déclaratives) branchées sur l'API. C'est l'amorce des « packs pays » éditables en interface.
- **Libre-service salarié, chat temps réel, échéancier de conformité tenant** (`TenantDeadlines.vue`).

### Problèmes constatés

1. **Le référentiel pays du front ignore la RDC.** `src/data/fiscal/countries.json` et `src/data/fiscal/profiles/` contiennent MA, FR, SN, CI et TN, mais **ni CD ni CG**. Les codes divergent aussi du backend : la Côte d'Ivoire est `CI` côté front et `CIV` côté backend, et TN n'existe pas côté backend.
   → Supprimer ces référentiels statiques et charger pays et profils depuis l'API. Corriger le code `CIV` en `CI` (ISO 3166-1 alpha-2) côté backend.
2. **Simulateur de paie codé en dur pour le Maroc.** `src/composables/usePayrollSimulator.js` duplique les taux CNSS, AMO et IR marocains en JavaScript, et il n'est utilisé nulle part (code mort).
   → Le supprimer et exposer un endpoint de simulation backend (`POST /payroll/simulate`) qui réutilise le `PayrollEngine`. On obtient une source de vérité unique, valable pour tous les pays, et la base du simulateur brut ↔ net USD/CDF (section 3).
3. **Jeton d'authentification stocké dans `localStorage`** (`services/api.js`, `stores/authStore.js`, `services/chatRealtime.js`). Il est exposé à toute faille XSS, ce qui est sensible pour des données de paie.
   → Passer à l'authentification SPA de Sanctum (cookie `HttpOnly` + CSRF), ou au minimum ajouter une CSP stricte et un jeton à durée courte.
4. **Composants géants.** `Entreprise.vue` fait 2 614 lignes, `EmployeeView.vue` 2 203, `EmployeeShow.vue` 1 484, `EditEmployee.vue` et `NewEmployee.vue` plus de 1 200 chacun, `router/index.js` 1 018. Il y a aussi une redondance probable entre `EmployeeView`, `EmployeeShow`, `NewEmployee` et `EditEmployee`.
   → Découper en sous-composants par onglet et factoriser un formulaire salarié unique (création et édition). Découper le routeur par module.
5. **Pratiquement aucun test.** Il n'y a qu'un fichier (`deadlines.payment.test.js`) et aucun lanceur de tests dans `package.json`.
   → Ajouter Vitest (composables, stores) et Playwright pour les parcours critiques : saisie salarié → calcul paie → bulletin → déclaration.
6. **i18n incomplète.** Une vingtaine de pages contiennent encore des libellés français en dur.
   → Terminer l'extraction et ajouter une règle ESLint (`vue/no-bare-strings-in-template`).
7. **Pas de PWA ni de mode hors-ligne.** Il n'y a ni manifest ni service worker. Le libre-service salarié (pointage, bulletins, congés) devrait être installable et tolérer les coupures réseau.
8. **Mobile Money limité à l'abonnement.** `config/mobileMoneyOperators.js` sert au paiement de l'abonnement SaaS, pas au versement des salaires. Le placeholder Orange Money est aussi un numéro marocain (+212) alors que la cible est la RDC.
   → Réutiliser ce catalogue pour le mode de paiement du salarié et la génération des lots de paiement.
9. **Pas de TypeScript.** Sur 110 000 lignes manipulant des montants, des devises et des statuts, TypeScript (au moins `checkJs` + JSDoc) réduirait fortement les régressions.
10. **Dépendances vieillissantes** (Vite 4, ESLint 8 en fin de vie).
    → Planifier une montée vers Vite 6 et ESLint 9.

---

## 7. Feuille de route proposée

### Phase 1 (0 à 3 mois) : « Vendable en RDC »
- Paie bi-devise USD/CDF avec taux BCC
- Personnes à charge et réduction IPR
- Matrice d'assujettissement par composant et par taxe
- INPP selon l'effectif, IERE
- Décompte final de fin de contrat
- Virements bancaires et Mobile Money
- Correction du matricule et scope global multi-tenant
- Front : RDC dans le référentiel pays (chargé depuis l’API), codes pays ISO alignés, authentification par cookie Sanctum
- Validation des taux par un cabinet local

### Phase 2 (3 à 6 mois) : « Différenciation »
- Export comptable SYSCOHADA
- Clôture de période et rappels rétroactifs
- Simulateur brut ↔ net (endpoint backend unique, suppression du simulateur JS marocain)
- Front : découpage des composants géants, Vitest + Playwright
- Intégration des pointeuses ZKTeco
- Appli mobile hors-ligne / PWA du libre-service salarié
- Récapitulatifs annuels

### Phase 3 (6 à 12 mois) : « Plateforme Afrique »
- Packs pays gérés en interface
- i18n anglais et portugais
- Zones CEMAC et UEMOA
- API ouverte et connecteurs bancaires
- Tableaux de bord RH (turnover, masse salariale, coût par site)

---

## 8. Positionnement face à Socium RH

Trois axes de différenciation :
1. **Transparence du calcul** : chaque ligne de bulletin s'explique et cite sa base légale.
2. **Télédéclaration prête à déposer** : fichiers CNSS et DGI directement exploitables.
3. **Adaptation au terrain** : WhatsApp, Mobile Money, mode hors-ligne, paie USD/CDF.

---

## 9. Avancement — Phase 1 (14 décembre 2026)

### Réalisé (backend `HR`)

| Chantier | Implémentation | Tests |
|---|---|---|
| Paie bi-devise USD/CDF | Table `exchange_rates` (taux officiel plateforme ou propre au tenant). Calcul en devise fiscale du pays, net reconverti en devise du contrat (`payment_currency`, `exchange_rate`, `net_payment` sur `payrolls`). Paie bloquée si le taux manque. API `GET/POST/DELETE /exchange-rates`. | `DrcPayrollPhaseOneTest`, `PhaseOneApiTest` |
| Personnes à charge et IPR | Table `employee_dependents` + API `employees/{id}/dependents`. Variable de formule `DEPENDENTS`. IPR RDC : `MIN(TAX_AMOUNT, BASE*0.3) * (1 - 0.02*MIN(DEPENDENTS, 9))`. | idem |
| Matrice d'assujettissement | `salary_components.excluded_tax_codes` (cotisations dont l'assiette exclut le composant) et `exemption_cap_formula` (plafond d'exonération, ex. logement `BASE_SALARY * 0.3`). | idem |
| INPP selon l'effectif, IERE | `legal_taxes.employer_formula` (INPP : 3 / 2 / 1 % via `HEADCOUNT`) et `legal_taxes.applies_if` (IERE : `IS_EXPAT`). Champs salarié `is_expatriate`, `nationality`. | idem |
| Décompte final | Table `final_settlements`, règles pays `database/data/termination-rules.json` (RDC : préavis 14 j + 7 j/an), congés encaissables, surcharges (convention collective). La validation crée des éléments variables `STC_*` dans la paie du mois de sortie. | `FinalSettlementTest` |
| Lots de paiement | Tables `payment_batches` / `payment_batch_items`, regroupement par mode, devise et opérateur Mobile Money, export CSV, « marquer payé » qui fait passer les paies en `paid`. Champs salarié `payment_method`, `bank_account`, `mobile_money_*` enfin modifiables par l'API. | `PaymentBatchTest` |
| Matricule par entreprise | Contrainte unique `(company_id, matricule)`. | `DrcPayrollPhaseOneTest` |
| Scope multi-tenant global | Trait `BelongsToCompany` sur 13 modèles : filtre automatique par entreprise de l'utilisateur connecté (hors super-admin et console). Un identifiant d'un autre tenant renvoie 404. | `PhaseOneApiTest`, `EmployeeProbationTest` |
| Codes pays ISO | `CIV` → `CI` (migration + seeders + JSON). | `LegalTaxSeederTest` |
| Auth SPA par cookie | Opt-in `SANCTUM_SPA_COOKIE=true` : session HttpOnly + CSRF pour le front, jeton Bearer conservé pour le mobile. | non testé de bout en bout (dépend du domaine) |

### Documents PDF
- **Bulletin bi-devise** : sous le net à payer (devise fiscale), bloc « Net versé en USD » avec le taux et sa date ; en-tête légal par pays (NIF / RCCM en RDC, NCC, NINEA, NIU…) au lieu des libellés marocains.
- **Solde de tout compte** (`GET /final-settlements/{id}/pdf`, bouton PDF dans l’historique) : identité, contrat, base de calcul, indemnités, rappel du bulletin de sortie (net CDF et net versé USD), reconnaissance et signatures ; filigrane BROUILLON / ANNULÉ.

### Justesse des montants
- **Salaire de référence du décompte** : moyenne des 12 derniers bulletins validés/payés **avant** le mois de sortie, en écartant les mois incomplets (jours payés < jours ouvrés), les bulletins annulés et les rubriques STC_ ; on retient le plus favorable entre cette moyenne et le salaire contractuel converti. Détail et mois écartés dans le décompte et le PDF.
- **Assiette imposable** plafonnée à zéro (elle devenait négative quand le brut n’était fait que d’avantages exonérés d’IPR mais soumis à CNSS).
- Démo RDC : paie au forfait (`lop_deduction_enabled=false`), numéro CNSS repris dans les PDF.

### Suite de tests
- **145 tests au vert** (973 assertions). Les 4 échecs antérieurs à la phase 1 étaient des défauts de tests, pas de l’application : schéma en mémoire incomplet pour le tableau de bord admin (tables performance et offboarding), tests d’offboarding qui comptaient aussi les données démo ajoutées depuis, et attente 403 devenue 404 avec le scope société (aucune fuite inter-sociétés constatée).

### Corrections de défauts découverts en cours de route
- **Variable `BASE` écrasée dans les formules** : `$variables + ['BASE' => …]` gardait le salaire de base au lieu de l'assiette de la taxe ou du composant (taxes de type formule, composants formule, modificateurs). Corrigé. ⚠️ Une formule existante qui utilisait `BASE` en pensant au salaire de base doit utiliser `BASE_SALARY`.
- **`lop_deduction_enabled` ignoré** : le réglage existait mais n'était jamais lu. Une entreprise sans pointage avait un salaire nul. Désactivé, les jours non pointés sont désormais payés (paie au forfait).

### Réalisé (front `front-bravo`)
- Suppression du code mort : référentiels fiscaux statiques (`data/fiscal/countries.json`, `profiles/*`), service mock des cotisations, simulateur marocain codé en dur.
- Formulaire cotisations : formule employeur et condition d'application.
- Formulaire composants : taxes exclues de l'assiette et plafond d'exonération (fr/en).
- Auth cookie opt-in (`VITE_AUTH_MODE=cookie`) ; le temps réel (Echo) passe par `apiClient`.
- Paie → **Taux de change** (`/payroll/exchange-rates`), **Lots de paiement** (`/payroll/payment-batches` : préparation, détail, téléchargement CSV, marquer payé, annuler, salariés écartés) et **Décomptes finaux** (`/payroll/final-settlements` : calcul, surcharges, brouillon, validation, annulation, historique).
- Fiche salarié → onglet **Fiscalité & paiement** : nationalité, expatrié, situation familiale, mode de paiement (banque / Mobile Money / espèces) et **personnes à charge**.
- Création d’un salarié (`NewEmployee`, étape 2) : section « Fiscalité & paiement » avec contrôle du Mobile Money, reprise dans le récapitulatif. Les URL des anciennes maquettes `/employees/:id` et `/employees/edit/:id` redirigent vers la fiche réelle ; le menu « Modifier » ouvre l’onglet Fiscalité & paiement.
- Traductions fr/en dans `i18n/locales/admin/statutory/`. Build Vite OK ; endpoints vérifiés en HTTP réel sur la base locale.

### Reste à faire pour clore la phase 1
1. **Validation juridique** de tous les paramètres `[À VALIDER]` (barème IPR, ordre plafond/réduction, IERE 25 %, assiettes CNSS du logement et du transport, préavis) par un cabinet RDC.
2. **Front, finitions** : vérification visuelle des nouveaux écrans dans le navigateur  ; les fichiers maquettes `EmployeeShow.vue` et `EditEmployee.vue` ne sont plus routés (redirection vers `/employees/view/:id`) et peuvent être supprimés.
3. **Formats bancaires réels** (Rawbank, Equity BCDC, TMB) et fichiers B2C des opérateurs Mobile Money.
4. **PDF, suites** : le pied du solde de tout compte affiche la note de règles « [À VALIDER] » tant que la validation juridique n’est pas faite. Démo RDC (régénérée en local le 14/12/2026) : 6 salariés dont un expatrié sous contrat USD (IERE, net versé en USD), taux USD→CDF mensuels propres à la société, personnes à charge, paiements banque / M-Pesa / Orange Money / Airtel Money, 3 mois de bulletins, noms entièrement fictifs, congé annuel RDC (12 j + 1 j par 5 ans d’ancienneté [À VALIDER], report, congés pris) visible sur le bulletin et le décompte final. Bulletin PDF ramené à une page A4 (lignes de présence nulles masquées).
5. **Mise en production** : `php artisan migrate` (fait en local) ; avant d'activer le mode cookie, configurer `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS` et les origines CORS.

## 10. Avancement — Phase 2

Suivi détaillé dans [`RESTE_A_FAIRE.md`](RESTE_A_FAIRE.md).

- **2.1 Export comptable SYSCOHADA (v1, 14/12/2026)** : journal de paie équilibré par période, ventilation personnel national / non national, comptes de tiers par matricule, surcharges de comptes par société, aperçu et CSV (« ; », UTF-8 BOM, décimales à virgule). Plan par défaut `[À VALIDER expert-comptable]`.
- **2.2 Clôture de période et rappels rétroactifs (v1, 14/12/2026)** : mois de paie figé après clôture (réouverture motivée et auditée) ; corrections par rappel ou trop-perçu calculé rubrique par rubrique et versé sur une période ouverte, sans jamais modifier le bulletin d'origine. Règle fiscale du rappel `[À VALIDER]`.
- **2.3 Simulateur brut ↔ net (v1, 14/12/2026)** : calcul sur hypothèse par le moteur réel, sans aucune écriture ; net → brut par itérations (ex. démo : net 1 500 USD pour un expatrié = base 1 899,88 USD, coût employeur 2 926 USD, 3 itérations).
- **2.4 Récapitulatifs annuels (v1, 14/12/2026)** : livre de paie annuel par salarié et par mois (colonnes de retenues et charges issues des codes réels des bulletins, donc multi-pays), CSV, attestation annuelle de rémunérations PDF par salarié. Modèle officiel de déclaration annuelle `[À VALIDER]`.
- **2.7 Qualité front (v1, 14/12/2026)** : ESLint et Vitest opérationnels (`npm run lint` : 0 erreur ; `npm test` : 26 tests), bug d'import corrigé dans `Toast.vue`, `EmployeeView.vue` allégé de 441 lignes. Playwright et CI restent à faire.
- **2.7 Qualité front (v2, 14/12/2026)** : CI GitHub Actions (API et front), Playwright (parcours hors-ligne du salarié vérifié dans Chromium), `EmployeeView.vue` et `NewEmployee.vue` découpés (1 478 et 621 lignes), 47 tests unitaires. `Entreprise.vue` identifiée comme maquette orpheline.
- **2.6 PWA hors-ligne, étapes A et B (14/12/2026)** : libre-service installable, consultable sans réseau (cache par salarié, effacé à la déconnexion), pages chargées à la demande ; correction d'une déconnexion forcée à l'ouverture hors-ligne. 
- **2.6 PWA hors-ligne, étapes C et D (14/12/2026)** : pointage et demandes de congé possibles sans réseau (file chiffrée, envoi automatique sans doublon, délai maximum 72 h, période clôturée refusée) ; code PIN obligatoire pour salariés et managers (chiffrement AES-GCM des données du téléphone, effacement après 5 erreurs) ; 3 derniers bulletins préchargés ; GPS à chaque pointage et contrôles anti-fraude (hors-ligne, sans GPS, GPS imprécis, hors zone du site, horloge décalée) remontés aux RH comme pointages « à vérifier ».
