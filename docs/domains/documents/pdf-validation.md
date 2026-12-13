# Validation des fichiers PDF — domaine Documents

## 1. Objet

Ce document décrit le comportement du validateur PDF intégré à
`DocumentFileStorage::assertValidPdf()`.

Le validateur est volontairement défensif : il vérifie la structure réelle du
fichier avant stockage. Il ne remplace ni un antivirus, ni un moteur de rendu
PDF, ni une bibliothèque de validation complète.

## 2. Structures prises en charge

Le validateur accepte :

- un en-tête `%PDF-1.x` ou `%PDF-2.x` ;
- une table xref classique (`xref` + `trailer`) ;
- une table xref sous forme de flux (`/Type /XRef`) ;
- des objets compressés dans un object stream (`/Type /ObjStm`) ;
- des révisions incrémentales reliées par `/Prev` ;
- un catalogue, une arborescence de pages et des pages avec un `MediaBox`
  valide ;
- plusieurs pages ;
- les flux encodés avec `FlateDecode` ;
- les prédicteurs PNG 10 à 15, avec `Columns` entre 1 et 10 000.

La chaîne de révisions incrémentales est limitée à 16 sections xref.

## 3. Filtres acceptés

Seul `FlateDecode` est accepté, sous la forme :

- `/Filter /FlateDecode` ;
- ou `/Filter [ /FlateDecode ]`.

Les prédicteurs `1` et `10` à `15` sont acceptés. Le prédicteur `1` signifie
« pas de prédiction ».

Tout autre filtre est refusé, même si le PDF est syntaxiquement valide. Cela
concerne notamment `LZWDecode`, `ASCIIHexDecode`, `ASCII85Decode`,
`RunLengthDecode`, `CCITTFaxDecode`, `JBIG2Decode` et `JPXDecode`.

Un PDF chiffré est refusé.

### Limites de compatibilité connues

- Les prédicteurs et `Columns` sont lus au premier niveau du dictionnaire de
  flux. Les paramètres imbriqués dans `/DecodeParms` ne sont pas interprétés.
- Les longueurs de flux indirectes (`/Length` référencé) ne sont pas résolues
  comme des références PDF ; le validateur retombe sur la délimitation
  `endstream`.
- Les références hybrides `/XRefStm` ne sont pas traitées explicitement.
- Les extensions d'object stream (`/Extends`) ne sont pas prises en charge.
- Les filtres autres que `FlateDecode` sont refusés, même s'ils sont valides.

## 4. Limites appliquées

| Limite | Valeur |
|---|---:|
| Taille maximale du fichier | 25 MiB |
| Taille d'un bloc de lecture xref classique | 2 MiB |
| Taille maximale d'un objet PDF brut | 1 MiB |
| Taille maximale d'un flux xref ou object stream | 16 MiB |
| Nombre maximal d'objets xref | 100 000 |
| Nombre maximal d'entrées par section xref | 100 000 |
| Nombre maximal de sections xref chaînées | 16 |
| Profondeur maximale de l'arborescence de pages | 32 |
| Nombre maximal de pages | 10 000 |
| Nombre maximal de références dans un tableau `/Kids` | 10 000 |
| Nombre maximal d'objets dans un object stream | 10 000 |
| `Columns` d'un prédicteur PNG | 1 à 10 000 |

Le validateur vérifie également la cohérence des offsets, des générations, du
`/Count` de l'arborescence et des dimensions de page.

## 5. Fichiers valides mais non pris en charge

Un fichier peut être un PDF valide au sens de la norme et être refusé par C2ME
lorsqu'il utilise :

- un filtre autre que `FlateDecode` ;
- un chiffrement ;
- une structure xref non reconnue par le parseur ;
- une fonctionnalité de rendu qui n'est pas nécessaire à la vérification
  structurelle mais qui dépasse les limites configurées.

Ces refus doivent être distingués d'un fichier réellement malformé :

- **invalide** : structure incohérente, offsets faux, xref cyclique, catalogue
  absent, page tree cyclique, flux tronqué ;
- **valide mais non pris en charge** : filtre ou chiffrement non supporté.

## 6. Fichiers refusés

Le validateur refuse notamment :

- un en-tête absent ou une version majeure autre que 1 ou 2 ;
- un `startxref` absent, hors limites ou incohérent ;
- un `/Prev` invalide ou cyclique ;
- une table xref tronquée ou incohérente ;
- un xref stream invalide ou tronqué ;
- un object stream invalide ;
- un PDF chiffré ;
- un catalogue absent ou invalide ;
- une arborescence de pages absente, vide ou cyclique ;
- une page sans dimensions valides ;
- un `/Count` incohérent ;
- un filtre non pris en charge ;
- un prédicteur invalide ;
- un flux excessif ou tronqué.

## 7. Bibliothèques externes

Aucune dépendance de validation PDF n'a été ajoutée dans ce lot.

Des bibliothèques PHP de lecture ou de manipulation PDF existent, mais elles ne
constituent pas automatiquement un validateur de sécurité structurel. Une
éventuelle migration devrait être précédée d'une comparaison sur :

- les filtres et chiffrements supportés ;
- les limites de mémoire et de temps ;
- le comportement face aux fichiers malveillants ;
- la couverture des xref streams et object streams ;
- la maintenance et les avis de sécurité.

Le validateur actuel reste la référence pour ce lot.

## 8. Tests de référence

Les tests de `tests/Feature/Domains/Documents/DocumentFileStorageTest.php`
couvrent :

- PDF minimal avec xref classique ;
- PDF représentatif avec plusieurs pages ;
- PDF avec xref stream compressé ;
- PDF avec object stream ;
- PDF avec révision incrémentale ;
- PDF avec filtre non pris en charge, avec un flux ASCIIHex valide ;
- PDF malformé, offsets incohérents, `/Prev` cyclique et arborescence de pages
  cyclique.

Les tests ne prouvent pas la compatibilité avec tous les producteurs PDF. Ils
documentent les structures explicitement supportées.
