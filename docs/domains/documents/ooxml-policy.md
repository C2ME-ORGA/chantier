# Politique OOXML — relations et objets incorporés

## 1. Objet

Ce document décrit la politique appliquée aux archives DOCX et XLSX par
`DocumentFileStorage::assertValidOoxml()`.

La validation porte sur :

- les entrées ZIP et leurs chemins ;
- les volumes et ratios de compression ;
- les types de contenu ;
- la partie principale du document ;
- les parties `.rels` ;
- les objets incorporés et composants actifs connus.

## 2. Relations internes

Une relation interne est acceptée si :

- `TargetMode` est absent ou vaut `Internal` ;
- `Target` est non vide ;
- `Target` ne contient ni caractère de contrôle, ni backslash brut ;
- `Target` ne porte pas de schéma URI externe ;
- le chemin, avant `?` ou `#`, ne contient ni backslash ni double séparateur
  `//` après la normalisation limitée décrite ci-dessous.

### Normalisation limitée des séparateurs

Pour détecter les chemins réseau, le validateur effectue uniquement les
opérations suivantes, sur une copie de la cible :

- décodage borné, au maximum quatre passes, des séquences `%25`, `%2f` et
  `%5c`, sans tenir compte de la casse hexadécimale ;
- inspection du chemin avant `?` ou `#` ;
- refus si ce chemin contient un backslash ou `//`.

Ce n'est pas un décodage URI général : les autres séquences encodées ne sont
pas interprétées et la cible d'origine reste utilisée pour la résolution OOXML.

Sont donc refusés :

- `//serveur/partage/image.png` ;
- `\\serveur\partage\image.png` ;
- `%2f%2fserveur/partage/image.png` ;
- `%5c%5cserveur%5cpartage%5cimage.png` ;
- les variantes à casse hexadécimale différente et les combinaisons équivalentes.

Restent acceptés, sous réserve des autres règles :

- `../media/image1.png` ;
- `media/image1.png` ;
- `/word/document.xml` ;
- `#ancre`.

Le validateur ne résout pas les cibles internes et ne vérifie pas que la partie
cible existe réellement dans l'archive.

## 3. Relations externes

Seules les relations de type **hyperlink** sont autorisées en mode `External` :

- `http://...` ;
- `https://...` ;
- `mailto:...`.

Toute autre relation externe est refusée, notamment :

- les images distantes ;
- les modèles ou pièces jointes distants ;
- les liens `file://`, UNC, chemins locaux ou `javascript:` ;
- les liens `ftp:` et autres schémas non explicitement autorisés.

Cette politique évite les ressources distantes et les comportements de suivi
lors de l'ouverture du document, tout en conservant les hyperliens HTTP(S) et
les liens de messagerie courants.

## 4. Objets incorporés et composants actifs

Sont refusés :

- les entrées sous `embeddings/`, `word/embeddings/` ou `xl/embeddings/` ;
- les entrées `activeX/` ou `word/activeX/` ;
- les noms contenant `oleObject` ou `vbaProject.bin` ;
- les relations de type OLE object, package, control, ActiveX, ActiveX
  control, VBA project, externalLink ou aFChunk.

Ces contenus peuvent embarquer du code, des contrôles actifs ou des objets
binaires qui ne relèvent pas de la politique documentaire de C2ME.

## 5. Relations malformées

Sont refusées :

- une partie `.rels` vide ou supérieure à 1 MiB ;
- un XML invalide ;
- un document XML avec DTD ou entité ;
- une racine autre que `Relationships` dans le namespace OPC ;
- un élément autre que `Relationship` dans cette racine ;
- un `Id`, `Type` ou `Target` absent ;
- un `Id` dupliqué ;
- un `TargetMode` inconnu ;
- une cible interne avec schéma URI ;
- une cible externe non hypertexte ou avec schéma interdit.

## 6. Limites

Les limites générales OOXML existantes restent applicables :

- 2 000 entrées maximum ;
- 100 MiB décompressés maximum ;
- ratio de compression maximal de 100 ;
- partie principale limitée à 10 MiB ;
- `[Content_Types].xml` limité à 1 MiB ;
- chaque partie `.rels` limitée à 1 MiB.

Les relations sont analysées avec un parseur XML non réseau, sans résolution
d'entités externes.

## 7. Tests

Les tests OOXML couvrent :

- un DOCX/XLSX standard valide ;
- une relation interne valide avec `../media/image1.png`, `media/image1.png`,
  `/word/document.xml` et `#ancre` ;
- une relation externe hypertexte HTTP et HTTPS ;
- une relation externe vers un fichier local ;
- des cibles internes réseau brutes et encodées `%2f`/`%5c` ;
- une relation OLE interdite sans entrée incorporée ;
- une entrée `embeddings/oleObject1.bin` interdite sans relation OLE ;
- une relation malformée : cible absente, type absent, XML invalide, mode
  inconnu ou relation externe non hypertexte.

## 8. Limites restantes

La politique repose sur les relations déclarées et les noms d'entrées connus.
Elle ne constitue pas un antivirus et ne détecte pas exhaustivement les contenus
actifs obfusqués ou les vulnérabilités d'un lecteur OOXML.

Ne sont notamment pas analysés :

- les parties `customUI` et leurs callbacks éventuels ;
- les médias SVG ou autres formats susceptibles de contenir du contenu actif ;
- les sous-documents internes et templates internes ;
- les contenus actifs obfusqués ou encodés selon des schémas non couverts.

Un contrôle antivirus ou une analyse de contenu plus poussée reste nécessaire
avant ouverture côté client.
