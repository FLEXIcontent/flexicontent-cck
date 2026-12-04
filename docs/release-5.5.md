# FLEXIcontent 5.5 — ce qui change depuis la 5.1

La version **5.1** a été publiée le **20 octobre 2026**. Depuis, la branche de développement n'a pas chômé : **173 pull requests ont été fusionnées** et **225 commits** ont été intégrés (état au 4 décembre 2026). La prochaine version porte le numéro **5.5** ; sa préparation a commencé avec la PR [#1391](https://github.com/FLEXIcontent/flexicontent-cck/pull/1391).

Voici un tour d'horizon des évolutions, suivi de la liste exhaustive des PR fusionnées. Les titres des PR sont conservés dans leur langue d'origine (anglais) afin de pouvoir les retrouver facilement sur GitHub.

## En bref

- **Sécurité** : droits d'accès vérifiés jusque dans les exports CSV, les résultats de recherche, les lots et les gestionnaires de fichiers ; actions sensibles protégées et URLs de miniatures signées.
- **Compatibilité** : Joomla 6 et 6.2.1 stabilisés, préparation pour Joomla 7, PHP 8.4/8.5 sans avertissement, et moins de jQuery.
- **Base de données** : passage à utf8mb4, migration optionnelle vers InnoDB, conformité au mode SQL strict et nettement moins de requêtes.
- **Fonctions** : avis et notes pour le champ Vote, valeurs de champs en lot, quotas de téléchargement par groupe, autocomplétion Google Places, limites par catégorie pour les auteurs, imports CSV améliorés.
- **Interface** : nouveau tableau de bord, cartes de champs et de médias, glisser-déposer avec Uppy, aperçus PDF/PowerPoint et meilleure accessibilité clavier.
- **Qualité** : une CI GitHub Actions et deux campagnes de correction issues des sites de démonstration Joomla 6.2.1.

## Sécurité et permissions : le fil rouge de cette version

C'est le thème le plus représenté : plus d'une PR sur cinq touche de près ou de loin aux droits. La PR [#1470](https://github.com/FLEXIcontent/flexicontent-cck/pull/1470) rassemble les corrections de sécurité revues pour les contenus, les fichiers et l'administration.

Les contrôles d'accès aux champs sont désormais appliqués là où les données sortent : exports CSV ([#1305](https://github.com/FLEXIcontent/flexicontent-cck/pull/1305)), résultats de recherche avancée ([#1306](https://github.com/FLEXIcontent/flexicontent-cck/pull/1306)) et suggestions de recherche ([#1370](https://github.com/FLEXIcontent/flexicontent-cck/pull/1370), [#1377](https://github.com/FLEXIcontent/flexicontent-cck/pull/1377)). Côté administration, les requêtes exigent `core.manage` ([#1374](https://github.com/FLEXIcontent/flexicontent-cck/pull/1374)) et les règles `core.api` de Joomla sont préservées lors des vérifications et réparations de permissions ([#1459](https://github.com/FLEXIcontent/flexicontent-cck/pull/1459)). Les ACL et les flux de travail orphelins sont supprimés avec les enregistrements ([#1328](https://github.com/FLEXIcontent/flexicontent-cck/pull/1328)).

La gestion des fichiers est aussi durcie : accès direct au gestionnaire filtré selon les droits ([#1354](https://github.com/FLEXIcontent/flexicontent-cck/pull/1354)), permission de modification vérifiée avant d'enregistrer les propriétés d'un fichier ([#1382](https://github.com/FLEXIcontent/flexicontent-cck/pull/1382)), noms de fichiers échappés ([#1336](https://github.com/FLEXIcontent/flexicontent-cck/pull/1336), [#1387](https://github.com/FLEXIcontent/flexicontent-cck/pull/1387)), téléchargements soumis à des quotas par groupe ([#1433](https://github.com/FLEXIcontent/flexicontent-cck/pull/1433)) et URLs phpThumb signées selon les réglages de sécurité ([#1289](https://github.com/FLEXIcontent/flexicontent-cck/pull/1289)). Les purges d'index et autres tâches sensibles nécessitent désormais un POST autorisé ([#1343](https://github.com/FLEXIcontent/flexicontent-cck/pull/1343)).

Les derniers correctifs prolongent ce chantier : l'enregistrement d'une règle depuis les formulaires de type, de champ et d'élément utilise désormais l'asset de l'enregistrement lui-même ([#1499](https://github.com/FLEXIcontent/flexicontent-cck/pull/1499)), et la PR [#1504](https://github.com/FLEXIcontent/flexicontent-cck/pull/1504) reprend les points de sécurité restants de [#1470](https://github.com/FLEXIcontent/flexicontent-cck/pull/1470) : import, formulaires utilisateur, miniatures, listes, recherche et votes.

## Joomla 6, cap sur Joomla 7, et PHP 8.5

La PR [#1391](https://github.com/FLEXIcontent/flexicontent-cck/pull/1391) ouvre officiellement la préparation de la 5.5 en corrigeant l'édition, les mises à jour, la recherche et le cache sur Joomla 5 et 6. Plusieurs lots successifs remplacent les API dépréciées de Joomla ([#1412](https://github.com/FLEXIcontent/flexicontent-cck/pull/1412)) et les flux d'édition et de gestion de Joomla 6 passent en JavaScript natif ([#1421](https://github.com/FLEXIcontent/flexicontent-cck/pull/1421)). Le code déprécié de `JError` disparaît ([#1401](https://github.com/FLEXIcontent/flexicontent-cck/pull/1401)) et les avertissements de `Joomla.editors.instances` sont éliminés ([#1398](https://github.com/FLEXIcontent/flexicontent-cck/pull/1398)).

Moins de jQuery également : le bouton Favoris ([#1413](https://github.com/FLEXIcontent/flexicontent-cck/pull/1413)), le sélecteur d'état ([#1414](https://github.com/FLEXIcontent/flexicontent-cck/pull/1414)) et le module `mod_flexicontent` ([#1408](https://github.com/FLEXIcontent/flexicontent-cck/pull/1408)) fonctionnent sans lui. Les scripts du module ne sont plus chargés que pour les mises en page qui les utilisent. Les installations Joomla 6 ([#1409](https://github.com/FLEXIcontent/flexicontent-cck/pull/1409)), les tags enregistrés lors de la sauvegarde d'un élément ([#1390](https://github.com/FLEXIcontent/flexicontent-cck/pull/1390)) et l'installation par la CLI Joomla ([#1364](https://github.com/FLEXIcontent/flexicontent-cck/pull/1364)) sont également corrigés.

Côté PHP, la version 8.4 ([#1367](https://github.com/FLEXIcontent/flexicontent-cck/pull/1367)) puis 8.5 ([#1400](https://github.com/FLEXIcontent/flexicontent-cck/pull/1400), [#1411](https://github.com/FLEXIcontent/flexicontent-cck/pull/1411), [#1410](https://github.com/FLEXIcontent/flexicontent-cck/pull/1410)) sont nettoyées de leurs avertissements de dépréciation, et la CI fait désormais échouer la compilation si de nouveaux apparaissent.

## Base de données : utf8mb4, InnoDB et SQL strict

Le chantier le plus structurant concerne les tables. Toutes les tables FLEXIcontent passent en **utf8mb4** ([#1418](https://github.com/FLEXIcontent/flexicontent-cck/pull/1418)), puis un **passage optionnel à InnoDB** est proposé, avec les adaptations qu'il implique pour la recherche ([#1419](https://github.com/FLEXIcontent/flexicontent-cck/pull/1419)). Une page dédiée affiche la progression et le résultat de la migration ([#1422](https://github.com/FLEXIcontent/flexicontent-cck/pull/1422)), et les cas particuliers — retour à MyISAM, dates nulles, tables créées plus tard — sont traités ([#1425](https://github.com/FLEXIcontent/flexicontent-cck/pull/1425)).

Les sauvegardes fonctionnent avec un serveur en **mode SQL strict** ([#1429](https://github.com/FLEXIcontent/flexicontent-cck/pull/1429)) : les requêtes problématiques avec `ONLY_FULL_GROUP_BY` sont réécrites ([#1428](https://github.com/FLEXIcontent/flexicontent-cck/pull/1428)), le réglage `sql_mode` du plugin est supprimé ([#1430](https://github.com/FLEXIcontent/flexicontent-cck/pull/1430)) et les `SQL_CALC_FOUND_ROWS` sont retirés du back-end comme du front-end ([#1420](https://github.com/FLEXIcontent/flexicontent-cck/pull/1420), [#1423](https://github.com/FLEXIcontent/flexicontent-cck/pull/1423)). Enfin, le nombre de requêtes par affichage baisse sensiblement : chargement des données d'élément ([#1396](https://github.com/FLEXIcontent/flexicontent-cck/pull/1396)), comptage des sous-catégories ([#1405](https://github.com/FLEXIcontent/flexicontent-cck/pull/1405)) et listes du gestionnaire ([#1406](https://github.com/FLEXIcontent/flexicontent-cck/pull/1406)). Les régressions détectées lors des migrations sont corrigées dans la foulée ([#1432](https://github.com/FLEXIcontent/flexicontent-cck/pull/1432)).

Le chantier est suivi par le ticket [#1399](https://github.com/FLEXIcontent/flexicontent-cck/issues/1399).

## De nouvelles fonctionnalités bien concrètes

Le champ **Vote** s'étend avec de véritables avis : étoiles, modération, résumé et filtre ([#1395](https://github.com/FLEXIcontent/flexicontent-cck/pull/1395)). Les microdonnées associées sont corrigées ([#1457](https://github.com/FLEXIcontent/flexicontent-cck/pull/1457)) et un incident avec des votes orphelins est résolu ([#1397](https://github.com/FLEXIcontent/flexicontent-cck/pull/1397)).

L'administration gagne l'**affectation de valeurs de champs personnalisés en lot** depuis « Batch > Update / Copy / Move » ([#1303](https://github.com/FLEXIcontent/flexicontent-cck/pull/1303)), ainsi que des outils de lot pour le gestionnaire de fichiers ([#1307](https://github.com/FLEXIcontent/flexicontent-cck/pull/1307)). Les auteurs peuvent être limités par nombre total d'éléments et par catégorie, y compris les descendants ([#1351](https://github.com/FLEXIcontent/flexicontent-cck/pull/1351), [#1352](https://github.com/FLEXIcontent/flexicontent-cck/pull/1352), [#1371](https://github.com/FLEXIcontent/flexicontent-cck/pull/1371)).

Le champ Adresse internationale migre vers l'**autocomplétion Google Places** ([#1435](https://github.com/FLEXIcontent/flexicontent-cck/pull/1435)), les numéros de téléphone affichent tous les pays quand aucun n'est sélectionné ([#1340](https://github.com/FLEXIcontent/flexicontent-cck/pull/1340)) et le champ Fichier accepte deux propriétés HTML supplémentaires ([#1355](https://github.com/FLEXIcontent/flexicontent-cck/pull/1355)).

Les allers-retours CSV sont améliorés : réimport de l'export de FLEXIcontent ([#1385](https://github.com/FLEXIcontent/flexicontent-cck/pull/1385)), correspondance exacte des noms de fichiers locaux ([#1384](https://github.com/FLEXIcontent/flexicontent-cck/pull/1384)), valeurs et séparateurs corrigés ([#1394](https://github.com/FLEXIcontent/flexicontent-cck/pull/1394)). L'import de tags ignore les doublons et fournit un rapport exportable en CSV ([#1453](https://github.com/FLEXIcontent/flexicontent-cck/pull/1453)). Les notifications peuvent être envoyées à des noms d'utilisateur ([#1369](https://github.com/FLEXIcontent/flexicontent-cck/pull/1369)).

## Interface, médias et accessibilité

Le back-end se refond avec un **tableau de bord personnalisable**, des outils de tableau communs à tous les gestionnaires, de nouveaux styles d'onglets et des cartes d'information pour le champ Fichier ([#1440](https://github.com/FLEXIcontent/flexicontent-cck/pull/1440)). Le glisser-déposer est de retour dans les champs et dans « My Files », avec le tableau de bord Uppy ([#1441](https://github.com/FLEXIcontent/flexicontent-cck/pull/1441)). Les aperçus s'enrichissent : PDF agrandis ([#1442](https://github.com/FLEXIcontent/flexicontent-cck/pull/1442)), diagrammes PowerPoint ([#1448](https://github.com/FLEXIcontent/flexicontent-cck/pull/1448)), fichiers audio ([#1445](https://github.com/FLEXIcontent/flexicontent-cck/pull/1445)), bibliothèque au style JA6 ([#1444](https://github.com/FLEXIcontent/flexicontent-cck/pull/1444)). Les actions des champs média sont unifiées et l'interface d'envoi est traduite ([#1449](https://github.com/FLEXIcontent/flexicontent-cck/pull/1449)).

Les gestionnaires gagnent des colonnes et des comptages utiles : colonnes `custom1`/`custom2` dans le gestionnaire de fichiers ([#1455](https://github.com/FLEXIcontent/flexicontent-cck/pull/1455)), colonnes et actions de ligne dans le sélecteur de fichiers ([#1458](https://github.com/FLEXIcontent/flexicontent-cck/pull/1458)), nombre d'éléments par catégorie et par tag ([#1452](https://github.com/FLEXIcontent/flexicontent-cck/pull/1452)).

L'accessibilité n'est pas oubliée : focus placé sur le champ invalide avec un lien depuis le résumé des erreurs ([#1466](https://github.com/FLEXIcontent/flexicontent-cck/pull/1466)), navigation au clavier dans les boîtes de dialogue ([#1335](https://github.com/FLEXIcontent/flexicontent-cck/pull/1335)), touches de focus dans GLightbox ([#1451](https://github.com/FLEXIcontent/flexicontent-cck/pull/1451)) et fermeture de « My Files » avec Échap ([#1467](https://github.com/FLEXIcontent/flexicontent-cck/pull/1467)). Les boutons d'administration deviennent de vrais boutons natifs ([#1437](https://github.com/FLEXIcontent/flexicontent-cck/pull/1437)).

Dernières finitions : le back-end ne trie plus les listes que par leurs propres clés de tri ([#1498](https://github.com/FLEXIcontent/flexicontent-cck/pull/1498)), les noms de modèles absents sont conservés dans les sélecteurs de mise en page ([#1500](https://github.com/FLEXIcontent/flexicontent-cck/pull/1500)), et le formulaire d'élément s'ouvre avec la version chargée pour la restauration ([#1503](https://github.com/FLEXIcontent/flexicontent-cck/pull/1503)).

## Recherche et multilingue

La recherche gagne en précision : les mots trop courts pour l'index sont retrouvés comme mots entiers ([#1488](https://github.com/FLEXIcontent/flexicontent-cck/pull/1488)), les extraits de résultats sont améliorés ([#1350](https://github.com/FLEXIcontent/flexicontent-cck/pull/1350)), l'autocomplétion de base est rétablie sur tous les champs autorisés ([#1393](https://github.com/FLEXIcontent/flexicontent-cck/pull/1393)) et les erreurs 500 des suggestions et de l'autocomplétion de tags sont corrigées ([#1417](https://github.com/FLEXIcontent/flexicontent-cck/pull/1417)). La recherche thaïlandaise « tous les mots » ([#1403](https://github.com/FLEXIcontent/flexicontent-cck/pull/1403)) et les langues sans espaces comme le chinois ([#1426](https://github.com/FLEXIcontent/flexicontent-cck/pull/1426)) sont pris en charge.

Côté traductions : libellés des suggestions dans la langue de la page ([#1454](https://github.com/FLEXIcontent/flexicontent-cck/pull/1454)), noms des types de champs traduits quand le plugin utilise une clé de langue ([#1436](https://github.com/FLEXIcontent/flexicontent-cck/pull/1436)), options « robots » traduites ([#1311](https://github.com/FLEXIcontent/flexicontent-cck/pull/1311)), fichier de langue des modèles d'e-mail rétabli ([#1368](https://github.com/FLEXIcontent/flexicontent-cck/pull/1368)) et URL de l'image Open Graph corrigées sur les installations en sous-répertoire ([#1461](https://github.com/FLEXIcontent/flexicontent-cck/pull/1461)).

La recherche textuelle est également nettoyée : les valeurs que le plugin de recherche ne lit plus sont supprimées ([#1497](https://github.com/FLEXIcontent/flexicontent-cck/pull/1497)), et la recherche « tous les mots » du plugin visiteur couvre désormais tous les champs ([#1505](https://github.com/FLEXIcontent/flexicontent-cck/pull/1505)).

## Qualité, tests et campagnes de correction

Un workflow **GitHub Actions** vérifie désormais la syntaxe et lance les scripts de régression à chaque changement ([#1378](https://github.com/FLEXIcontent/flexicontent-cck/pull/1378)). Deux campagnes de correction menées sur les sites de démonstration Joomla 6.2.1 ont permis de régler de nombreux défauts : recherche, routage AJAX, relations inverses ([#1469](https://github.com/FLEXIcontent/flexicontent-cck/pull/1469)) puis **27 défauts** dans les formulaires, champs, catégories, formulaires de recherche et sélecteurs de fichiers ([#1496](https://github.com/FLEXIcontent/flexicontent-cck/pull/1496)).

Une attention particulière est portée aux échecs de sauvegarde : les téléversements échoués ne sont plus silencieusement ignorés ([#1468](https://github.com/FLEXIcontent/flexicontent-cck/pull/1468)), les erreurs restent affichées au lieu de provoquer un HTTP 500 ([#1427](https://github.com/FLEXIcontent/flexicontent-cck/pull/1427)) et la catégorie imposée par le menu de soumission est validée avant la sauvegarde d'un nouvel élément ([#1460](https://github.com/FLEXIcontent/flexicontent-cck/pull/1460)). Les avertissements et variables non définies sont traqués ([#1372](https://github.com/FLEXIcontent/flexicontent-cck/pull/1372), [#1464](https://github.com/FLEXIcontent/flexicontent-cck/pull/1464), [#1366](https://github.com/FLEXIcontent/flexicontent-cck/pull/1366)).

Les derniers contrôles portent sur la mise à jour de Smart Search uniquement lorsque le plugin est activé ([#1501](https://github.com/FLEXIcontent/flexicontent-cck/pull/1501)), la vérification côté serveur des champs personnalisés requis ([#1502](https://github.com/FLEXIcontent/flexicontent-cck/pull/1502)) et les propriétés de fichiers héritées qui ne doivent plus bloquer le tableau de bord après installation ([#1507](https://github.com/FLEXIcontent/flexicontent-cck/pull/1507)).

## Annexe — les 173 pull requests fusionnées depuis v5.1

Période couverte : du 20 octobre 2026 (publication de la v5.1) au 4 décembre 2026. Les PR sont regroupées par thème et classées par date de fusion.

### Sécurité, permissions et protection des données (32 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1305](https://github.com/FLEXIcontent/flexicontent-cck/pull/1305) | Enforce field view access in CSV exports | 2026-11-01 |
| [#1306](https://github.com/FLEXIcontent/flexicontent-cck/pull/1306) | Respect field view access in advanced search results | 2026-11-01 |
| [#1322](https://github.com/FLEXIcontent/flexicontent-cck/pull/1322) | Make the permission reports work on Joomla 4/5 | 2026-11-04 |
| [#1330](https://github.com/FLEXIcontent/flexicontent-cck/pull/1330) | Translate permission report legends and fix the global actions fallback | 2026-11-04 |
| [#1328](https://github.com/FLEXIcontent/flexicontent-cck/pull/1328) | Delete ACL assets and workflow rows with permanently removed records | 2026-11-04 |
| [#1334](https://github.com/FLEXIcontent/flexicontent-cck/pull/1334) | Show the no-access warning instead of an error page | 2026-11-05 |
| [#1342](https://github.com/FLEXIcontent/flexicontent-cck/pull/1342) | Escape field values in the radio, checkbox and slider filters | 2026-11-05 |
| [#1338](https://github.com/FLEXIcontent/flexicontent-cck/pull/1338) | Check the temporary file name of chunked uploads | 2026-11-05 |
| [#1336](https://github.com/FLEXIcontent/flexicontent-cck/pull/1336) | Escape stored values in the file edit form | 2026-11-05 |
| [#1343](https://github.com/FLEXIcontent/flexicontent-cck/pull/1343) | Require authorized POSTs for index purge and normalize task origins | 2026-11-05 |
| [#1354](https://github.com/FLEXIcontent/flexicontent-cck/pull/1354) | Gate direct frontend file-manager requests by management or authoring access | 2026-11-12 |
| [#1357](https://github.com/FLEXIcontent/flexicontent-cck/pull/1357) | Guard administrator layouts, maintenance tasks and template copies | 2026-11-12 |
| [#1358](https://github.com/FLEXIcontent/flexicontent-cck/pull/1358) | Enforce cache identity, batch permissions and file assignments | 2026-11-12 |
| [#1356](https://github.com/FLEXIcontent/flexicontent-cck/pull/1356) | Escape translated item fields and legacy select/media output | 2026-11-12 |
| [#1362](https://github.com/FLEXIcontent/flexicontent-cck/pull/1362) | Respect target edit permissions and independent category flags in association propagation | 2026-11-14 |
| [#1370](https://github.com/FLEXIcontent/flexicontent-cck/pull/1370) | Search suggestions: respect field, category and type view access | 2026-11-14 |
| [#1373](https://github.com/FLEXIcontent/flexicontent-cck/pull/1373) | Batch field values: check edit permission for each selected item | 2026-11-14 |
| [#1374](https://github.com/FLEXIcontent/flexicontent-cck/pull/1374) | Require core.manage for FLEXIcontent administrator requests | 2026-11-14 |
| [#1382](https://github.com/FLEXIcontent/flexicontent-cck/pull/1382) | File and Media file fields: check file edit permission before saving file properties | 2026-11-14 |
| [#1381](https://github.com/FLEXIcontent/flexicontent-cck/pull/1381) | Non-translatable tags: check edit permission on associated items | 2026-11-14 |
| [#1377](https://github.com/FLEXIcontent/flexicontent-cck/pull/1377) | Search suggestions: check field access in the fields source | 2026-11-14 |
| [#1379](https://github.com/FLEXIcontent/flexicontent-cck/pull/1379) | Escape item titles in the association field and the Items list badges | 2026-11-14 |
| [#1380](https://github.com/FLEXIcontent/flexicontent-cck/pull/1380) | Frontend item form: show the no-access message without markup | 2026-11-14 |
| [#1387](https://github.com/FLEXIcontent/flexicontent-cck/pull/1387) | Escape stored filenames in the file edit form | 2026-11-15 |
| [#1386](https://github.com/FLEXIcontent/flexicontent-cck/pull/1386) | Check edit permission of associated items when sharing non-translatable categories | 2026-11-15 |
| [#1404](https://github.com/FLEXIcontent/flexicontent-cck/pull/1404) | Escape the value shown in the "invalid calendar date" message | 2026-11-17 |
| [#1431](https://github.com/FLEXIcontent/flexicontent-cck/pull/1431) | Image field: remove the upload code that no request can reach | 2026-11-19 |
| [#1289](https://github.com/FLEXIcontent/flexicontent-cck/pull/1289) | Signed phpThumb thumbnail URLs with Thumbnail security settings | 2026-11-26 |
| [#1459](https://github.com/FLEXIcontent/flexicontent-cck/pull/1459) | Preserve Joomla core.api rules during permission checks and repairs | 2026-11-27 |
| [#1470](https://github.com/FLEXIcontent/flexicontent-cck/pull/1470) | Apply reviewed security fixes for content, files and administration | 2026-11-30 |
| [#1499](https://github.com/FLEXIcontent/flexicontent-cck/pull/1499) | Store a rule saved at once in the type, field and item forms on the record's own asset | 2026-11-30 |
| [#1504](https://github.com/FLEXIcontent/flexicontent-cck/pull/1504) | Follow-up to #1470: import, user forms, thumbnails, lists, text search, forms and review votes | 2026-12-01 |

### Compatibilité Joomla et modernisation du code (30 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1308](https://github.com/FLEXIcontent/flexicontent-cck/pull/1308) | Restore native AJAX forms after failed save requests | 2026-11-01 |
| [#1313](https://github.com/FLEXIcontent/flexicontent-cck/pull/1313) | Fix Finder plugin constructor TypeError on Joomla 4/5 | 2026-11-02 |
| [#1315](https://github.com/FLEXIcontent/flexicontent-cck/pull/1315) | Fix Choices.js conflict on Joomla 5 | 2026-11-03 |
| [#1325](https://github.com/FLEXIcontent/flexicontent-cck/pull/1325) | flexi-lib.js: make the fc_init*() plugin checks work | 2026-11-04 |
| [#1324](https://github.com/FLEXIcontent/flexicontent-cck/pull/1324) | Attach Bootstrap tooltips to .hasTooltip on Joomla 4/5 | 2026-11-04 |
| [#1323](https://github.com/FLEXIcontent/flexicontent-cck/pull/1323) | Pass HTMLHelper::image() attributes as an array | 2026-11-04 |
| [#1339](https://github.com/FLEXIcontent/flexicontent-cck/pull/1339) | Let templates and plugins adjust Choices.js and Select2 selects | 2026-11-05 |
| [#1361](https://github.com/FLEXIcontent/flexicontent-cck/pull/1361) | Render notification conditions through Joomla MailTemplate static loader | 2026-11-14 |
| [#1364](https://github.com/FLEXIcontent/flexicontent-cck/pull/1364) | Let the Joomla CLI install and update FLEXIcontent | 2026-11-14 |
| [#1367](https://github.com/FLEXIcontent/flexicontent-cck/pull/1367) | Remove PHP 8.4 deprecation notices | 2026-11-14 |
| [#1375](https://github.com/FLEXIcontent/flexicontent-cck/pull/1375) | New items: use the creation date as modification date on Joomla 4+ | 2026-11-14 |
| [#1376](https://github.com/FLEXIcontent/flexicontent-cck/pull/1376) | Choices.js mode: no jQuery errors on site pages | 2026-11-14 |
| [#1388](https://github.com/FLEXIcontent/flexicontent-cck/pull/1388) | Search: fix "Class ContentHelperRoute not found" on Joomla 6 | 2026-11-15 |
| [#1390](https://github.com/FLEXIcontent/flexicontent-cck/pull/1390) | Joomla 6: write the Joomla tags of an item again on save | 2026-11-15 |
| [#1389](https://github.com/FLEXIcontent/flexicontent-cck/pull/1389) | Choices.js mode: load jQuery for the search view form | 2026-11-15 |
| [#1391](https://github.com/FLEXIcontent/flexicontent-cck/pull/1391) | Prepare 5.5: fix Joomla 5/6 editing, upgrades, search and caching | 2026-11-15 |
| [#1398](https://github.com/FLEXIcontent/flexicontent-cck/pull/1398) | Item form: stop the Joomla.editors.instances deprecation warnings | 2026-11-17 |
| [#1401](https://github.com/FLEXIcontent/flexicontent-cck/pull/1401) | Replace calls of the removed JError class | 2026-11-17 |
| [#1400](https://github.com/FLEXIcontent/flexicontent-cck/pull/1400) | PHP 8.5: canonical cast names, and fail CI on deprecations | 2026-11-17 |
| [#1408](https://github.com/FLEXIcontent/flexicontent-cck/pull/1408) | mod_flexicontent: load scripts only for the layouts that use them; no jQuery errors on a jQuery-free front end | 2026-11-17 |
| [#1409](https://github.com/FLEXIcontent/flexicontent-cck/pull/1409) | Joomla 6 default install: fix the language pack task and the JSitemap data source | 2026-11-17 |
| [#1410](https://github.com/FLEXIcontent/flexicontent-cck/pull/1410) | Bundled libraries: remove the JSON fallback, PdfToText without PHP 8 deprecations | 2026-11-17 |
| [#1411](https://github.com/FLEXIcontent/flexicontent-cck/pull/1411) | PHP 8.5: no run-time deprecations from the item form, item save, file upload and Types list | 2026-11-17 |
| [#1412](https://github.com/FLEXIcontent/flexicontent-cck/pull/1412) | Joomla 7: replace the deprecated Factory calls that have an exact equivalent | 2026-11-17 |
| [#1414](https://github.com/FLEXIcontent/flexicontent-cck/pull/1414) | State selector: works without jQuery | 2026-11-17 |
| [#1413](https://github.com/FLEXIcontent/flexicontent-cck/pull/1413) | Favourites: the button works without jQuery, and draws an SVG heart instead of PNG images | 2026-11-17 |
| [#1427](https://github.com/FLEXIcontent/flexicontent-cck/pull/1427) | Back end: HTTP 500 instead of the message when a save is refused (setError() is gone in Joomla 5 and 6) | 2026-11-19 |
| [#1421](https://github.com/FLEXIcontent/flexicontent-cck/pull/1421) | Migrate Joomla 6 editor and manager workflows to native JavaScript | 2026-11-23 |
| [#1437](https://github.com/FLEXIcontent/flexicontent-cck/pull/1437) | Use native buttons for administrator actions | 2026-11-24 |
| [#1464](https://github.com/FLEXIcontent/flexicontent-cck/pull/1464) | Handle null indexed field values without a PHP deprecation | 2026-11-27 |

### Base de données, migrations et performances (13 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1406](https://github.com/FLEXIcontent/flexicontent-cck/pull/1406) | Items manager: faster list and total queries, one state-button model per type | 2026-11-17 |
| [#1405](https://github.com/FLEXIcontent/flexicontent-cck/pull/1405) | Category view: count sub-category items with one query instead of one per category | 2026-11-17 |
| [#1396](https://github.com/FLEXIcontent/flexicontent-cck/pull/1396) | Run fewer queries per page view when loading item data | 2026-11-17 |
| [#1418](https://github.com/FLEXIcontent/flexicontent-cck/pull/1418) | utf8mb4 for all FLEXIcontent tables (#1399, step 1) | 2026-11-18 |
| [#1419](https://github.com/FLEXIcontent/flexicontent-cck/pull/1419) | Optional move to InnoDB, with the search changes it needs (#1399, step 2) | 2026-11-18 |
| [#1420](https://github.com/FLEXIcontent/flexicontent-cck/pull/1420) | SQL clean-up: SQL_CALC_FOUND_ROWS in the back end, row-existence checks, two GROUP BY queries | 2026-11-18 |
| [#1422](https://github.com/FLEXIcontent/flexicontent-cck/pull/1422) | InnoDB page: show progress and result in the table list (#1399) | 2026-11-19 |
| [#1423](https://github.com/FLEXIcontent/flexicontent-cck/pull/1423) | Front-end lists: total from the list query instead of SQL_CALC_FOUND_ROWS | 2026-11-19 |
| [#1425](https://github.com/FLEXIcontent/flexicontent-cck/pull/1425) | InnoDB follow-ups: the way back to MyISAM, zero-date defaults, tables created later | 2026-11-19 |
| [#1428](https://github.com/FLEXIcontent/flexicontent-cck/pull/1428) | SQL clean-up: the eleven grouped queries that ONLY_FULL_GROUP_BY still rejects | 2026-11-19 |
| [#1429](https://github.com/FLEXIcontent/flexicontent-cck/pull/1429) | Saves work with the database in strict mode: items, tags, files, CSV import, over-long names | 2026-11-19 |
| [#1430](https://github.com/FLEXIcontent/flexicontent-cck/pull/1430) | Run in Joomla's SQL mode: the plugin's sql_mode line removed, and the five saves that still needed it | 2026-11-19 |
| [#1432](https://github.com/FLEXIcontent/flexicontent-cck/pull/1432) | Fix database upgrade, migration and search regressions | 2026-11-20 |

### Nouvelles fonctionnalités et contenu (28 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1303](https://github.com/FLEXIcontent/flexicontent-cck/pull/1303) | Add batch setting of custom field values in Batch > Update / Copy / Move | 2026-10-22 |
| [#1307](https://github.com/FLEXIcontent/flexicontent-cck/pull/1307) | File manager batch tools and orphaned files, category paths, import separator hint | 2026-11-01 |
| [#1332](https://github.com/FLEXIcontent/flexicontent-cck/pull/1332) | Stop parallel requests from blocking new items with an expired upload session error | 2026-11-04 |
| [#1333](https://github.com/FLEXIcontent/flexicontent-cck/pull/1333) | Import tool: fix PHP 8.1+ crash on step > 1 and keep form data after returning to the form | 2026-11-05 |
| [#1341](https://github.com/FLEXIcontent/flexicontent-cck/pull/1341) | Address field: show marker names and images in the custom marker list | 2026-11-05 |
| [#1340](https://github.com/FLEXIcontent/flexicontent-cck/pull/1340) | Phone numbers field: list all countries when none are chosen | 2026-11-05 |
| [#1337](https://github.com/FLEXIcontent/flexicontent-cck/pull/1337) | Remove front-page rows when items are deleted | 2026-11-05 |
| [#1345](https://github.com/FLEXIcontent/flexicontent-cck/pull/1345) | Report rejected field writes and accurate batch counts | 2026-11-05 |
| [#1346](https://github.com/FLEXIcontent/flexicontent-cck/pull/1346) | Edit file data from the item form and tidy the file edit form | 2026-11-05 |
| [#1348](https://github.com/FLEXIcontent/flexicontent-cck/pull/1348) | Fix file editor saves, download names and advanced settings | 2026-11-07 |
| [#1351](https://github.com/FLEXIcontent/flexicontent-cck/pull/1351) | Author's items: limit/exclude multiple categories incl. descendants | 2026-11-09 |
| [#1352](https://github.com/FLEXIcontent/flexicontent-cck/pull/1352) | Author's items: add total and per-category item limits | 2026-11-09 |
| [#1355](https://github.com/FLEXIcontent/flexicontent-cck/pull/1355) | Add two custom HTML properties to files (File field) | 2026-11-12 |
| [#1360](https://github.com/FLEXIcontent/flexicontent-cck/pull/1360) | Preserve custom file properties when rebuilding search indexes | 2026-11-14 |
| [#1365](https://github.com/FLEXIcontent/flexicontent-cck/pull/1365) | File manager: fix adding a file link from the Joomla media folders | 2026-11-14 |
| [#1369](https://github.com/FLEXIcontent/flexicontent-cck/pull/1369) | Notifications: send to usernames in the user id/names lists | 2026-11-14 |
| [#1371](https://github.com/FLEXIcontent/flexicontent-cck/pull/1371) | Author's items: apply the item limits without Override configuration | 2026-11-14 |
| [#1385](https://github.com/FLEXIcontent/flexicontent-cck/pull/1385) | Import: re-import FLEXIcontent's own CSV export | 2026-11-14 |
| [#1384](https://github.com/FLEXIcontent/flexicontent-cck/pull/1384) | Import: match local file names exactly | 2026-11-14 |
| [#1394](https://github.com/FLEXIcontent/flexicontent-cck/pull/1394) | Fix category CSV export values and delimiter quoting | 2026-11-16 |
| [#1402](https://github.com/FLEXIcontent/flexicontent-cck/pull/1402) | System plugin: mirror a Featured toggle only when Joomla's Articles manager makes it | 2026-11-17 |
| [#1395](https://github.com/FLEXIcontent/flexicontent-cck/pull/1395) | Reviews for the Voting field: rating stars, moderation, summary and filter | 2026-11-17 |
| [#1433](https://github.com/FLEXIcontent/flexicontent-cck/pull/1433) | Download limits: per-group quotas for File and MediaFile downloads | 2026-11-23 |
| [#1435](https://github.com/FLEXIcontent/flexicontent-cck/pull/1435) | Migrate the International Address field to the new Google Places autocomplete widget | 2026-11-23 |
| [#1453](https://github.com/FLEXIcontent/flexicontent-cck/pull/1453) | Tag import: skip duplicates and show a report with CSV export | 2026-11-25 |
| [#1457](https://github.com/FLEXIcontent/flexicontent-cck/pull/1457) | Voting: fix rating microdata (remove itemReviewed) | 2026-11-26 |
| [#1462](https://github.com/FLEXIcontent/flexicontent-cck/pull/1462) | Show the configured moderation state on new contributor items | 2026-11-27 |
| [#1468](https://github.com/FLEXIcontent/flexicontent-cck/pull/1468) | Prevent item saves from silently dropping failed uploads | 2026-11-27 |

### Interface, médias et expérience utilisateur (40 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1304](https://github.com/FLEXIcontent/flexicontent-cck/pull/1304) | Rating fixes, Choices.js tag/filter improvements, stepped Translate progress, JSitemap plugin | 2026-10-23 |
| [#1309](https://github.com/FLEXIcontent/flexicontent-cck/pull/1309) | Remove undefined prefixes from version preview labels | 2026-11-01 |
| [#1312](https://github.com/FLEXIcontent/flexicontent-cck/pull/1312) | Column chooser: untick columns hidden on smaller screens | 2026-11-01 |
| [#1314](https://github.com/FLEXIcontent/flexicontent-cck/pull/1314) | Open the right category from the category Edit button and the com_categories redirect | 2026-11-03 |
| [#1316](https://github.com/FLEXIcontent/flexicontent-cck/pull/1316) | Use Joomla's icons for the Groups and Templates screens | 2026-11-04 |
| [#1317](https://github.com/FLEXIcontent/flexicontent-cck/pull/1317) | Open the inline form notes on Joomla 4 and 5 | 2026-11-04 |
| [#1331](https://github.com/FLEXIcontent/flexicontent-cck/pull/1331) | Show a normal message for an invalid template folder | 2026-11-04 |
| [#1329](https://github.com/FLEXIcontent/flexicontent-cck/pull/1329) | Keep administrator menus and shortcuts working on Statistics | 2026-11-04 |
| [#1327](https://github.com/FLEXIcontent/flexicontent-cck/pull/1327) | Warn before leaving an item with unsaved changes | 2026-11-04 |
| [#1326](https://github.com/FLEXIcontent/flexicontent-cck/pull/1326) | Make item save buttons keyboard accessible | 2026-11-04 |
| [#1335](https://github.com/FLEXIcontent/flexicontent-cck/pull/1335) | Move keyboard focus into dialogs that load a page | 2026-11-05 |
| [#1347](https://github.com/FLEXIcontent/flexicontent-cck/pull/1347) | Keep checkout lock buttons inline in Atum | 2026-11-07 |
| [#1349](https://github.com/FLEXIcontent/flexicontent-cck/pull/1349) | Fix Choices relation picker and selected-item dragging | 2026-11-07 |
| [#1383](https://github.com/FLEXIcontent/flexicontent-cck/pull/1383) | Image field: new values start empty and open their own properties | 2026-11-14 |
| [#1407](https://github.com/FLEXIcontent/flexicontent-cck/pull/1407) | Use the real thumbnail widths in srcset (grid category template, mod_flexicontent) | 2026-11-17 |
| [#1434](https://github.com/FLEXIcontent/flexicontent-cck/pull/1434) | Fix false unsaved-changes prompts from idle item widgets | 2026-11-23 |
| [#1438](https://github.com/FLEXIcontent/flexicontent-cck/pull/1438) | Fix thumbnail resizing in the Image field and file picker | 2026-11-24 |
| [#1441](https://github.com/FLEXIcontent/flexicontent-cck/pull/1441) | Restore drag-and-drop uploads in fields and My Files with Uppy | 2026-11-24 |
| [#1442](https://github.com/FLEXIcontent/flexicontent-cck/pull/1442) | Keep upload cards open and expand PDF previews | 2026-11-24 |
| [#1444](https://github.com/FLEXIcontent/flexicontent-cck/pull/1444) | Open the JA6-style library from the My Files field icon | 2026-11-24 |
| [#1445](https://github.com/FLEXIcontent/flexicontent-cck/pull/1445) | Improve file and audio previews and link file deletion guidance | 2026-11-24 |
| [#1440](https://github.com/FLEXIcontent/flexicontent-cck/pull/1440) | Backend redesign: customizable dashboard, table tools for all managers, type tabs styles, File field info boxes and tooltip | 2026-11-24 |
| [#1447](https://github.com/FLEXIcontent/flexicontent-cck/pull/1447) | Polish media cards in the item editor | 2026-11-24 |
| [#1446](https://github.com/FLEXIcontent/flexicontent-cck/pull/1446) | Show the full placeholder in empty editor multiselects | 2026-11-24 |
| [#1448](https://github.com/FLEXIcontent/flexicontent-cck/pull/1448) | Preview PowerPoint slides in the upload dialog and lightbox | 2026-11-24 |
| [#1449](https://github.com/FLEXIcontent/flexicontent-cck/pull/1449) | Unify media field actions and translate the upload interface | 2026-11-24 |
| [#1450](https://github.com/FLEXIcontent/flexicontent-cck/pull/1450) | Fetch Shared Media on Enter and align the player toolbar | 2026-11-24 |
| [#1451](https://github.com/FLEXIcontent/flexicontent-cck/pull/1451) | Fix focus handling in GLightbox previews | 2026-11-24 |
| [#1452](https://github.com/FLEXIcontent/flexicontent-cck/pull/1452) | Items manager: item counts for categories and tags, tag chips, table joint, file card heading | 2026-11-24 |
| [#1456](https://github.com/FLEXIcontent/flexicontent-cck/pull/1456) | File field: remove the inline "File properties" panel | 2026-11-26 |
| [#1455](https://github.com/FLEXIcontent/flexicontent-cck/pull/1455) | File manager: custom1/custom2 columns, shown only when enabled | 2026-11-26 |
| [#1458](https://github.com/FLEXIcontent/flexicontent-cck/pull/1458) | File picker: fix filters panel, add columns and row actions | 2026-11-26 |
| [#1463](https://github.com/FLEXIcontent/flexicontent-cck/pull/1463) | Reveal and focus the required Shared Media URL on failed validation | 2026-11-27 |
| [#1467](https://github.com/FLEXIcontent/flexicontent-cck/pull/1467) | Close My Files with Escape inside the picker iframe | 2026-11-27 |
| [#1465](https://github.com/FLEXIcontent/flexicontent-cck/pull/1465) | Use the configured column count to initialize Masonry | 2026-11-27 |
| [#1466](https://github.com/FLEXIcontent/flexicontent-cck/pull/1466) | Focus the invalid editor field and link to it from the error summary | 2026-11-27 |
| [#1495](https://github.com/FLEXIcontent/flexicontent-cck/pull/1495) | Fill the "Form is being submitted" progress bar over five seconds again | 2026-11-30 |
| [#1498](https://github.com/FLEXIcontent/flexicontent-cck/pull/1498) | Back-end lists order only by their own sort keys | 2026-11-30 |
| [#1500](https://github.com/FLEXIcontent/flexicontent-cck/pull/1500) | Keep stored names of missing templates in the layout multi-selects | 2026-11-30 |
| [#1503](https://github.com/FLEXIcontent/flexicontent-cck/pull/1503) | Open the item form with the version loaded for the restore task | 2026-11-30 |

### Recherche, autocomplétion et multilingue (15 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1311](https://github.com/FLEXIcontent/flexicontent-cck/pull/1311) | Translate robots options in the type form | 2026-11-01 |
| [#1350](https://github.com/FLEXIcontent/flexicontent-cck/pull/1350) | Improve search result snippets: highlighting, categories, per-type display | 2026-11-07 |
| [#1353](https://github.com/FLEXIcontent/flexicontent-cck/pull/1353) | Use content type settings in module rich search suggestions + Fix Descriptions | 2026-11-10 |
| [#1359](https://github.com/FLEXIcontent/flexicontent-cck/pull/1359) | Apply Non-translatable option to main and secondary categories | 2026-11-13 |
| [#1368](https://github.com/FLEXIcontent/flexicontent-cck/pull/1368) | Restore en-GB.flexicontent.ini for the mail templates | 2026-11-14 |
| [#1393](https://github.com/FLEXIcontent/flexicontent-cck/pull/1393) | Restore Basic autocomplete across permitted fields | 2026-11-16 |
| [#1403](https://github.com/FLEXIcontent/flexicontent-cck/pull/1403) | Advanced search: fix the title condition of the Thai "all words" search | 2026-11-17 |
| [#1417](https://github.com/FLEXIcontent/flexicontent-cck/pull/1417) | Search suggestions and tag autocomplete answer HTTP 500 on master | 2026-11-18 |
| [#1426](https://github.com/FLEXIcontent/flexicontent-cck/pull/1426) | "No space languages": works for Chinese text on a site in another language | 2026-11-19 |
| [#1436](https://github.com/FLEXIcontent/flexicontent-cck/pull/1436) | Show translated names for field types whose plugin is named with a language key | 2026-11-23 |
| [#1454](https://github.com/FLEXIcontent/flexicontent-cck/pull/1454) | Translate search suggestion labels into the page language | 2026-11-25 |
| [#1461](https://github.com/FLEXIcontent/flexicontent-cck/pull/1461) | Resolve Open Graph image URLs correctly on subdirectory installs | 2026-11-27 |
| [#1488](https://github.com/FLEXIcontent/flexicontent-cck/pull/1488) | Search words that are too short for the index as whole words, on category pages and the search page | 2026-11-30 |
| [#1497](https://github.com/FLEXIcontent/flexicontent-cck/pull/1497) | Remove the values that the text search of the search plugin no longer reads | 2026-11-30 |
| [#1505](https://github.com/FLEXIcontent/flexicontent-cck/pull/1505) | Follow-up to #1504: text search in the fields of the visitor, all words across fields | 2026-12-01 |

### Qualité, tests et correction de défauts (15 PR)

| PR | Titre | Fusionnée le |
| --- | --- | --- |
| [#1344](https://github.com/FLEXIcontent/flexicontent-cck/pull/1344) | Remove test files added by #1343 | 2026-11-05 |
| [#1363](https://github.com/FLEXIcontent/flexicontent-cck/pull/1363) | Update the remote-size test for the file editor helper | 2026-11-14 |
| [#1366](https://github.com/FLEXIcontent/flexicontent-cck/pull/1366) | Reviews: avoid an undefined array key warning in the filters | 2026-11-14 |
| [#1372](https://github.com/FLEXIcontent/flexicontent-cck/pull/1372) | Avoid undefined variable warnings in search results, advanced search module and grid template | 2026-11-14 |
| [#1378](https://github.com/FLEXIcontent/flexicontent-cck/pull/1378) | Add a GitHub Actions workflow for the syntax check and regression scripts | 2026-11-15 |
| [#1397](https://github.com/FLEXIcontent/flexicontent-cck/pull/1397) | Fix fatal error when an item has extra votes but no row in the ratings table | 2026-11-17 |
| [#1415](https://github.com/FLEXIcontent/flexicontent-cck/pull/1415) | Follow-ups to #1396–#1411 from a second review, plus the voting field's page language | 2026-11-18 |
| [#1416](https://github.com/FLEXIcontent/flexicontent-cck/pull/1416) | Items manager: no rating for items without votes; nested folders are created again | 2026-11-18 |
| [#1443](https://github.com/FLEXIcontent/flexicontent-cck/pull/1443) | Update copyright year to 2026 | 2026-11-24 |
| [#1460](https://github.com/FLEXIcontent/flexicontent-cck/pull/1460) | Validate the fixed submission-menu category before saving a new item | 2026-11-27 |
| [#1469](https://github.com/FLEXIcontent/flexicontent-cck/pull/1469) | Fix search, AJAX routing, reverse relations and other faults found on the Joomla 6.2.1 demo sites | 2026-11-28 |
| [#1496](https://github.com/FLEXIcontent/flexicontent-cck/pull/1496) | Fix 27 faults found on the Joomla 6.2.1 demo sites: forms, fields, categories, search form and file picker | 2026-11-30 |
| [#1501](https://github.com/FLEXIcontent/flexicontent-cck/pull/1501) | Update Smart Search only when the Content - Smart Search plugin is enabled, and keep a failing plugin from breaking a change | 2026-11-30 |
| [#1502](https://github.com/FLEXIcontent/flexicontent-cck/pull/1502) | Check required custom fields on the server when the item form is saved | 2026-11-30 |
| [#1507](https://github.com/FLEXIcontent/flexicontent-cck/pull/1507) | Keep inherited file properties from blocking the FLEXIcontent dashboard | 2026-12-03 |

---

*Article établi à partir des [releases](https://github.com/FLEXIcontent/flexicontent-cck/releases) et des pull requests fusionnées du dépôt [FLEXIcontent/flexicontent-cck](https://github.com/FLEXIcontent/flexicontent-cck).*
