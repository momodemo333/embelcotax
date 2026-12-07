# emBelcotax — fiches 281.50 belges pour Dolibarr

[![Licence : GPL v3](https://img.shields.io/badge/Licence-GPLv3-blue.svg)](LICENSE)
[![Dolibarr](https://img.shields.io/badge/Dolibarr-%E2%89%A5%2021-brightgreen.svg)](https://www.dolibarr.org)
[![Dernière version](https://img.shields.io/github/v/release/momodemo333/embelcotax)](https://github.com/momodemo333/embelcotax/releases/latest)

**emBelcotax** prépare les **fiches fiscales 281.50** (commissions, honoraires,
avantages de toute nature et frais payés à des non-salariés) à partir des
factures fournisseurs de Dolibarr, et produit le **fichier JSON Lines accepté par
Belcotax-on-web 2.0** pour les revenus 2026 et suivants. Gratuit et libre (GPL v3).

*English: see [README.md](README.md).*

## Pourquoi

À partir des revenus 2026, Belcotax-on-web n'accepte plus le XML : les fiches se
déposent en **JSON Lines** (fichier ou API). Le relevé 325.50 et ses totaux de
contrôle disparaissent. emBelcotax suit les schémas JSON officiels du SPF Finances
et contrôle chaque fichier avant que vous ne le déposiez.

Aucune fiche 281.50 n'est due quand une **facture TVA régulière** a été émise par
un fournisseur assujetti établi dans l'UE, en Norvège, en Islande ou au
Liechtenstein (art. 57, al. 3, CIR 92), ni quand le total par bénéficiaire ne
dépasse pas **250 € par an**. La plupart des factures fournisseurs sont donc hors
champ : le cœur du module est de vous aider à **repérer les bénéficiaires
réellement concernés** (professions exonérées comme les médecins ou les
intermédiaires d'assurance, personnes non assujetties, fournisseurs hors EEE,
avantages offerts à des indépendants…), puis à calculer leurs montants.

## Fonctionnalités

- **Bénéficiaires à qualifier** : fournisseurs ayant des factures dans l'année,
  avec des signaux (pas de n° TVA, aucune TVA facturée, hors UE/EEE, compte ou
  catégorie d'une rubrique 281.50, particulier) et décision groupée « soumis /
  non soumis ». La décision reste humaine.
- **Onglet Belcotax du tiers** : personne physique ou organisation, numéro de
  registre national (donnée sensible, droit dédié, masqué sinon), numéro BCE
  (déduit du n° TVA belge), NIF étranger, profession, rubrique par défaut, rue /
  numéro / boîte.
- **Contrôle des identifiants** : modulo 97 du numéro national (nés avant et
  après 2000, numéros bis) et du numéro BCE, données minimales exigées par
  Belcotax pour le débiteur et chaque bénéficiaire.
- **Règles de rubrique** par préfixe de compte comptable (PCMN : 61320
  commissions → a, 61321 honoraires → b, proposées à l'installation) ou par
  catégorie de produit/service ; sinon rubrique par défaut du fournisseur.
- **Déclaration annuelle** : montants par rubrique a) commissions, b) honoraires,
  c) avantages de toute nature (TVA comprise), d) frais — hors TVA, avoirs
  déduits, jamais négatifs ; montant réellement payé dans l'année (zone 2065,
  mention « néant » si rien n'a été payé) ; seuil de 250 € (paramétrable) ;
  détail cliquable jusqu'aux lignes de factures.
- **Ajustements manuels tracés** (motif obligatoire, historique conservé),
  inclusion ou exclusion forcée d'une fiche.
- **Validation** : anomalies bloquantes, instantané figé des données des
  bénéficiaires, fichier `.jsonl` contrôlé contre les **schémas JSON officiels
  embarqués**, empreinte SHA-256.
- **Envoi et correction** : référence de l'envoi Belcotax-on-web ; réouverture
  d'une déclaration envoyée, la validation suivante produit aussi un **fichier
  rectificatif** avec seulement les fiches modifiées (même clé = remplacement)
  et les suppressions.
- **Exports de contrôle** : CSV, récapitulatif PDF (remplace l'ancien 325.50),
  copie PDF de chaque fiche pour le bénéficiaire.
- Français, néerlandais et anglais ; droits ; multi-société (une déclaration
  par entité).

## Captures

| Déclaration annuelle | Bénéficiaires à qualifier |
|---|---|
| ![Déclaration](docs/screenshots/declaration.png) | ![Candidats](docs/screenshots/candidates.png) |

| Détail et ajustement d'une fiche | Onglet Belcotax d'un fournisseur |
|---|---|
| ![Fiche](docs/screenshots/fiche.png) | ![Bénéficiaire](docs/screenshots/beneficiary.png) |

## Installation

Prérequis : Dolibarr ≥ 21 (testé sur la 23), PHP ≥ 8.1, MySQL ou MariaDB,
modules *Tiers* et *Fournisseurs* activés.

1. Téléchargez `module_embelcotax-x.y.z.zip` depuis la
   [dernière version](https://github.com/momodemo333/embelcotax/releases/latest)
   et installez-le via *Accueil → Configuration → Modules → Déployer/installer un
   module externe*, ou décompressez-le dans `htdocs/custom/` (dossier
   `embelcotax`). Avec Git :
   `git clone https://github.com/momodemo333/embelcotax.git htdocs/custom/embelcotax`.
   En production, préférez le zip : un clone place aussi `.git/` et `tests/`
   sous la racine web (`tests/` est fermé par un `.htaccess` sous Apache ;
   fermez `.git/` dans la configuration du serveur web).
2. Activez **emBelcotax** dans *Configuration → Modules* (modules financiers).
3. Ouvrez la configuration : débiteur (votre société : dénomination, n° BCE,
   adresse) et personne de contact (e-mail et langue obligatoires pour Belcotax).
4. Donnez les droits aux utilisateurs concernés (lecture, modification,
   déclaration, configuration, données sensibles). Les fiches et l'onglet
   Belcotax suivent aussi les droits Dolibarr sur les tiers (consulter les tiers,
   et « voir tous les tiers » pour un utilisateur limité à ses clients).
   Télécharger le fichier Belcotax exige « déclarer » **et** « données
   sensibles », car il contient les numéros nationaux en clair.

Ensuite : *Facturation → Belcotax 281.50* — qualifiez vos fournisseurs, créez la
déclaration de l'année, vérifiez, validez, déposez le fichier sur
[Belcotax-on-web](https://finances.belgium.be/fr/E-services/Belcotaxonweb) et
enregistrez l'envoi. Voir le [guide d'utilisation](docs/USER-GUIDE.md).

## Limites connues

- **Schémas officiels provisoires.** Les schémas JSON des revenus 2026 sont la
  version « préouverture » du SPF (novembre 2026) ; la brochure définitive est
  annoncée pour décembre 2026 et Belcotax-on-web 2.0 ouvre en février 2027.
  L'identifiant de schéma est paramétrable et une mise à jour du module suivra
  tout changement.
- **Pas encore de dépôt réel testé.** Les fichiers sont contrôlés localement
  contre les schémas officiels (et recoupés avec un validateur JSON Schema de
  référence), pas dans l'environnement de test de Belcotax-on-web, qui exige une
  connexion eID. Déposez d'abord votre fichier dans le **module de test**.
- La zone 2205 (« annule et remplace ») est désactivée par défaut : renvoyer une
  fiche avec la même clé la remplace déjà, et le SPF n'a pas précisé quand 2205
  est attendue.
- Les codes pays à 3 chiffres viennent de l'annexe 1 de la brochure Belcotax
  2025 (doublons historiques écartés) ; un code manquant ou discutable peut être
  forcé dans la configuration.
- Une fiche porte sur l'année de la **date de facture** ; les charges à
  rattacher, notes de frais et paiements divers ne sont pas lus : ajustez la
  fiche à la main. Les factures fournisseurs abandonnées sont ignorées.
- Le montant payé (zone 2065) est ramené à la base déclarée au prorata de chaque
  facture ; vérifiez-le sur les factures à plusieurs taux de TVA ou avec acomptes.
- Les autres fiches (281.30 non-résidents, 281.45 droits d'auteur…), le XML des
  revenus ≤ 2025 et le dépôt par l'API Belcotax ne sont pas couverts.
- Le traitement des sociétés établies hors EEE (abonnements logiciels, par
  exemple) est à confirmer avec votre comptable.

## Confidentialité

Le module ne fait aucun appel réseau de lui-même. Quand Dolibarr vérifie les
mises à jour (Configuration > Modules > « Vérifier les mises à jour », ou de
lui-même si `CHECKLASTVERSION_EXTERNALMODULE` est activé), il lit la dernière
version sur e-dem.com. Depuis la version 1.0.1, cette vérification des mises à jour
transmet des statistiques anonymes : version du module, de Dolibarr et de PHP
(majeure.mineure), mode production ou développement, et un identifiant
d'installation haché non réversible (SHA-256 de l'`instance_unique_id` de
Dolibarr, qui ne quitte jamais votre serveur). Aucun nom de société, e-mail,
adresse de votre Dolibarr, nom d'hôte ni chemin n'est transmis, et e-dem.com ne
conserve qu'un préfixe d'IP tronqué. Rien n'est envoyé en dehors d'une
vérification des mises à jour. Voir la
[politique de confidentialité d'e-dem.com](https://www.e-dem.com/fr/politique-confidentialite).

## Avertissement

emBelcotax vous aide à préparer vos fiches 281.50. **Vous et votre comptable
restez responsables** du choix des bénéficiaires, des montants et du dépôt. Le
module n'est ni affilié au SPF Finances, ni approuvé par lui. Fourni sans
garantie (GPL v3, articles 15 et 16).

## Développement

```bash
composer install
make lint
make test                      # PHPUnit, règles pures (sans base)
php tests/Integration/run_integration.php --rollback   # dans le conteneur Dolibarr ; base inchangée
make build-release             # zip dans dist/
```

Contributions bienvenues : voir [CONTRIBUTING.md](CONTRIBUTING.md). Failles de
sécurité : [SECURITY.md](SECURITY.md).

## Auteur et support

**Morgan Demoulin — [E-dem](https://www.e-dem.com)**, intégrateur Dolibarr en
Belgique. Page produit : <https://www.e-dem.com/fr/produits/embelcotax>.
Support commercial, installation et adaptations possibles via E-dem.

Licence : [GPL-3.0-or-later](LICENSE).
