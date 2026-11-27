# emBelcotax — guide d'utilisation

> emBelcotax aide à préparer les fiches 281.50 ; vous et votre comptable restez
> responsables de la déclaration. Module sans lien avec le SPF Finances.

## 1. Configuration (une fois)

*Configuration → Modules → emBelcotax* (ou *Facturation → Belcotax 281.50 → Configuration*).

- **Débiteur** : votre société. Dénomination, **numéro BCE** (déduit du n° TVA
  belge de la société si vide), rue, numéro, boîte, code postal, commune, pays.
  Un débiteur personne physique indique son numéro national.
- **Personne de contact** : e-mail et langue (fr, nl ou de) **obligatoires** ;
  téléphone au format international accepté.
- **Calcul** : seuil (250 € par défaut) ; option « seulement les lignes couvertes
  par une règle ».
- **Fichier** : préfixe des clés (unique pour votre société : ne le changez plus
  après un premier envoi), identifiant du schéma, codes pays forcés.
- Onglet **Règles de rubrique** : préfixe de compte comptable ou catégorie de
  produit/service → rubrique. Proposées à l'installation : 61320 → a)
  commissions, 61321 → b) honoraires.
- Droits : lecture, modification, déclaration, configuration et **données
  sensibles** (numéro national visible et modifiable seulement avec ce droit ;
  le téléchargement du fichier Belcotax exige « déclaration » et « données
  sensibles »). Les fiches suivent aussi les droits Dolibarr sur les tiers.
- Sans rubrique par défaut ni règle, les factures d'un fournisseur soumis sont
  signalées « lignes sans rubrique » et bloquent la validation.

## 2. Qualifier les fournisseurs

*Facturation → Belcotax 281.50 → Bénéficiaires à qualifier*.

La liste reprend les fournisseurs ayant des factures validées dans l'année, avec
des signaux : pas de n° TVA, aucune TVA facturée, hors UE/EEE, compte ou
catégorie 281.50, particulier. Rappel de la règle : **aucune fiche** si une
facture TVA régulière a été émise par un assujetti établi dans l'UE, en Norvège,
en Islande ou au Liechtenstein. Cochez les fournisseurs et marquez-les « soumis »
ou « non soumis ».

Complétez ensuite l'**onglet Belcotax** du tiers : type (personne physique ou
organisation, déduit du type de tiers sinon), numéro national ou numéro BCE,
prénom et nom (personne physique), rue / numéro / boîte si l'adresse du tiers
est en un seul bloc, profession (honoraires), nature des avantages (rubrique c),
rubrique par défaut. Les contrôles s'affichent en bas de l'onglet.

## 3. Déclaration de l'année

*Facturation → Belcotax 281.50*, choisissez l'année, **Créer la déclaration**.

Pour chaque bénéficiaire soumis : rubriques a) à d) (hors TVA, avoirs déduits ;
TVA comprise pour les avantages de toute nature), total e), montant payé dans
l'année g). Les factures retenues sont celles dont la **date de facture** est
dans l'année ; le montant payé reprend les paiements de l'année, même de factures
d'autres années. Une fiche n'est déclarée que si le total dépasse le seuil (sauf
inclusion forcée).

Cliquez sur un bénéficiaire pour voir les lignes de factures retenues, ajuster
un montant (**motif obligatoire**, historique conservé), forcer ou exclure la
fiche, ajouter un commentaire (zone 2099). **Recalculer** relit les factures
sans écraser les montants ajustés.

## 4. Valider, déposer, enregistrer l'envoi

**Valider et produire le fichier** : les anomalies bloquantes sont listées
(identification, adresse du débiteur, e-mail du contact…). La validation fige
les données des bénéficiaires et produit `belcotax-28150-<année>-….jsonl`,
contrôlé contre les schémas officiels, avec son empreinte SHA-256.

Déposez le fichier sur Belcotax-on-web (testez d'abord dans le **module de
test**), puis **Marquer comme envoyée** avec la référence de l'envoi.

Exports : CSV de contrôle, récapitulatif PDF (il remplace l'ancien relevé
325.50, qui n'existe plus dans Belcotax-on-web 2.0), copie PDF de chaque fiche
pour le bénéficiaire.

## 5. Corriger une déclaration envoyée

**Rouvrir pour correction**, modifiez, puis validez à nouveau. Deux fichiers sont
produits : le fichier complet et un **fichier rectificatif** qui ne contient que
les fiches modifiées depuis le dernier envoi (même clé : Belcotax remplace la
fiche) et des lignes de suppression pour les fiches exclues. Déposez l'un ou
l'autre. Les fichiers ne sont plus acceptés après le 30 septembre de la
troisième année qui suit l'année des revenus.

## 6. Calendrier

Revenus 2026 : dépôt au plus tard le **29 juin 2027** ; Belcotax-on-web 2.0
ouvre en février 2027. Seuls les fichiers JSON Lines sont acceptés pour les
revenus 2026.

## FAQ

**Faut-il une fiche pour mon comptable, mon avocat, mon fournisseur de
logiciels ?** Pas s'il vous a remis une facture TVA régulière et qu'il est
assujetti établi dans l'UE/EEE. Oui en général pour un médecin, un
intermédiaire d'assurance ou un formateur exonérés de TVA, une personne non
assujettie, ou pour des avantages offerts à un indépendant.

**Le seuil de 125 € ?** Remplacé par un seuil légal de 250 € par bénéficiaire et
par an depuis 2022.

**Le numéro national est-il obligatoire ?** Pour un bénéficiaire personne
physique, le numéro national **ou** nom et adresse complète suffisent
aujourd'hui ; la mention du numéro national deviendra obligatoire au plus tard
le 1er janvier 2028.

**Et le relevé 325.50 ?** Il n'existe plus comme document technique dans
Belcotax-on-web 2.0 ; le récapitulatif PDF du module sert de contrôle interne.
