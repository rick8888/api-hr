# API publique et webhooks (3.3)

L'API publique permet à un logiciel tiers (ERP, comptabilité, outil de pointage, banque) de lire les
données RH d'**une** société et d'être prévenu des événements importants. Elle est gérée par
l'administrateur de la société dans **Paramètres → API et webhooks**.

## Authentification

1. Créez une clé d'API en choisissant ses droits. Le jeton (`sirh_…`) n'est affiché **qu'une fois**.
   Seule son empreinte SHA-256 est conservée.
2. Envoyez-le à chaque appel :

```http
GET /api/public/v1/employees
Authorization: Bearer sirh_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
Accept: application/json
```

| Réponse | Signification |
| --- | --- |
| 401 | Clé absente, invalide, expirée ou révoquée |
| 403 | La clé n'a pas le droit demandé, ou la société est inactive |
| 429 | Plus de 120 appels par minute |

Droits disponibles :

| Droit | Accès |
| --- | --- |
| `employees.read` | Salariés |
| `payroll.read` | Bulletins **validés ou payés** |
| `leave.read` | Soldes de congés |

## Points d'accès

Base : `https://<votre-serveur>/api/public/v1`. Listes paginées : `?page=`, `?per_page=` (100 maximum).
Réponse : `{ "data": [...], "meta": { "current_page", "last_page", "per_page", "total" } }`.

### `GET /employees` — droit `employees.read`

Filtres : `updated_since` (date ISO, pour une synchronisation incrémentale) et `active` (`1` ou `0`).

```json
{
  "id": 12, "matricule": "KO-001", "first_name": "Nadia", "last_name": "Kalala",
  "email": "nadia@exemple.cd", "phone": "+243810000000", "department": "Production",
  "job_title": "Opératrice", "contract_type": "CDI",
  "site": { "id": 3, "name": "Kolwezi", "code": "KOL" },
  "hired_at": "2024-03-01", "terminated_at": null, "is_active": true,
  "updated_at": "2026-12-16T09:30:00+01:00"
}
```

### `GET /employees/{matricule}` — droit `employees.read`

Renvoie un salarié, ou 404 s'il n'existe pas.

### `GET /payrolls?period=AAAA-MM` — droit `payroll.read`

Filtre facultatif : `matricule`. Seuls les bulletins validés ou payés sont renvoyés.

```json
{
  "id": 501, "matricule": "KO-001", "employee_name": "Nadia Kalala", "period": "2026-11",
  "status": "validated", "currency": "CDF", "gross": 2800000, "taxable": 2604000, "net": 2210000,
  "total_employee_charges": 140000, "total_employer_charges": 364000,
  "payment_currency": "USD", "net_payment": 789.29, "paid_at": null,
  "lines": [{ "code": "BASE", "label": "Salaire de base", "type": "earning", "amount": 2800000 }]
}
```

### `GET /leave-balances?year=AAAA` — droit `leave.read`

Renvoie, par salarié et par type de congé : `matricule`, `leave_type`, `leave_type_name`, `year`,
`entitled`, `carried_forward` et `additional`.

## Webhooks

Déclarez une adresse **HTTPS** publique et les événements voulus. Le secret (`whsec_…`) n'est
affiché qu'une fois. Les adresses internes (localhost, réseau privé) sont refusées.

| Événement | Quand |
| --- | --- |
| `employee.created` | Création d'un salarié (écran ou import) |
| `employee.updated` | Modification d'une fiche salarié |
| `payroll.validated` | Bulletin validé |
| `payroll.paid` | Bulletin payé (lot de paiement confirmé) |
| `leave_request.approved` | Demande de congé approuvée |
| `ping` | Bouton « Tester » |

Chaque appel est un `POST` JSON :

```json
{ "id": "5b0c…-uuid", "event": "payroll.validated", "created_at": "2026-12-16T10:00:00+01:00",
  "company_id": 4, "data": { "...": "même format que l'API" } }
```

En-têtes envoyés :

| En-tête | Contenu |
| --- | --- |
| `X-Sirh-Event` | Nom de l'événement |
| `X-Sirh-Delivery` | Identifiant unique de l'envoi, à utiliser pour ignorer les doublons |
| `X-Sirh-Timestamp` | Horodatage Unix |
| `X-Sirh-Signature` | `sha256=` suivi du HMAC-SHA256 hexadécimal de `{timestamp}.{corps brut}`, calculé avec le secret |

**Vérifier la signature (PHP)**

```php
$expected = 'sha256='.hash_hmac('sha256', $_SERVER['HTTP_X_SIRH_TIMESTAMP'].'.'.file_get_contents('php://input'), $secret);
if (! hash_equals($expected, $_SERVER['HTTP_X_SIRH_SIGNATURE'])) { http_response_code(401); exit; }
// Refuser aussi un horodatage de plus de 5 minutes (rejeu).
```

**Vérifier la signature (Node.js)**

```js
const expected = "sha256=" + crypto.createHmac("sha256", secret).update(`${req.headers["x-sirh-timestamp"]}.${rawBody}`).digest("hex");
const ok = crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(req.headers["x-sirh-signature"]));
```

Répondez par un code 2xx en moins de 10 secondes. Sinon l'envoi est retenté jusqu'à 5 fois
(après 1 min, 5 min, 30 min et 2 h). Le résultat de chaque envoi est visible dans l'écran
« API et webhooks ».

**En production** : les envois passent par la file d'attente Laravel. Il faut donc qu'un `php artisan
queue:work` tourne en permanence, par exemple avec Supervisor.
