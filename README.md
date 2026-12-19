# Jeedom Enedis — robust-sync (community fork)

Ce dépôt est un **fork communautaire non officiel** du plugin [Jeedom Enedis](https://github.com/jeedom/plugin-enedis). Les développements spécifiques présentés ici se trouvent dans la branche **`robust-sync`** du dépôt [cgail914/plugin-enedis](https://github.com/cgail914/plugin-enedis/tree/robust-sync).

> Ce projet n'est pas une publication officielle Jeedom et ne garantit pas la disponibilité des données auprès d'Enedis. Le plugin utilise toujours le service Enedis via Jeedom Cloud : un fork ne contourne ni les quotas, ni les périodes pour lesquelles Enedis n'a pas de mesures.

## Objectif

Mieux gérer les retards de publication des mesures Enedis et les trous dans l'historique Jeedom, sans supprimer les données déjà présentes.

## Principales modifications de `robust-sync`

- **Rattrapage automatique glissant sur 90 jours** : détection des journées manquantes pour les consommations journalières et les puissances maximales ; recherche des demi-heures manquantes dans la courbe de charge.
- **Courbe de charge** : priorité aux cinq jours récents, puis au maximum une requête de rattrapage supplémentaire de cinq jours par passage et par flux, lorsque la fenêtre ne chevauche pas la période récente.
- **Historique** : conservation des mesures existantes ; ajout des mesures absentes et correction des valeurs modifiées, sans supprimer les périodes que l'API ne retourne pas.
- **Cumuls mensuels et annuels** : reconstruction à partir des consommations journalières stockées lorsque le rafraîchissement automatique enregistre de nouvelles données.
- **Planification** : créneaux à **08 h, 10 h, 12 h, 14 h et 16 h** tant que des données sont à récupérer, sous réserve de quotas et de temporisations. En l'absence de données en attente, le prochain passage est planifié à 08 h le lendemain.
- **Quotas** : temporisation après les erreurs Enedis `900804` et les dépassements de quota du service Jeedom Cloud.
- **Journalisation** : une absence de courbe de charge signalée par le `Not Found` spécifique d'Enedis est journalisée en `INFO` ; les historiques incomplets également. Les autres erreurs et quotas restent signalés séparément.

**Limites connues :**
- Une donnée réellement absente chez Enedis ne peut pas être reconstruite par le plugin.
- Les trous sortent du rattrapage automatique après 90 jours. La fonction **Ajout historiques** reste disponible pour des tentatives manuelles sur des périodes plus anciennes.
- La récupération manuelle des courbes de charge couvre une fenêtre de **sept jours** à partir de la date sélectionnée ; elle ne reconstitue pas automatiquement une année.
- La récupération manuelle des données journalières utilise le chemin historique de calcul des cumuls, distinct du recalcul automatique. Vérifier les cumuls après un import ancien ou partiel.
- Ce fork a été testé sur une installation Jeedom particulière ; il ne constitue pas une certification de compatibilité avec toutes les versions Jeedom et PHP.

## Installation / mise à jour manuelle

Installer et configurer d'abord le plugin Enedis officiel dans Jeedom, avec les autorisations Enedis habituelles. **Sauvegarder Jeedom avant de remplacer des fichiers du plugin.**

Sur le serveur Jeedom, pour obtenir cette branche :

```bash
sudo git clone --branch robust-sync --single-branch https://github.com/cgail914/plugin-enedis.git /opt/plugin-enedis-dev
```

> Si `/opt/plugin-enedis-dev` existe déjà, **ne pas cloner une deuxième fois** : utiliser `git pull` ci-dessous.

Pour synchroniser le dépôt local avec les nouveaux commits :

```bash
git -C /opt/plugin-enedis-dev pull --ff-only origin robust-sync
```

Pour déployer **uniquement la classe principale** (utile lors des modifications qui ne touchent que ce fichier) :

```bash
sudo cp /opt/plugin-enedis-dev/core/class/enedis.class.php /var/www/html/plugins/enedis/core/class/
```

**Important :** cette commande ne copie **pas** tous les fichiers modifiés du fork. Pour une première installation complète de ses fonctionnalités, les autres fichiers du plugin modifiés sur la branche (le cas échéant) doivent également être déployés en conservant la structure de répertoires. Ne pas recopier aveuglément des fichiers locaux de configuration ni écraser des personnalisations sans sauvegarde.

Pour contrôler la classe installée :

```bash
cmp /opt/plugin-enedis-dev/core/class/enedis.class.php /var/www/html/plugins/enedis/core/class/enedis.class.php && echo 'OK : identiques'
```

Les mises à jour effectuées depuis le Market Jeedom peuvent remplacer ces fichiers manuellement modifiés : vérifier après une mise à jour officielle.

## Vérification

Consulter le journal `enedis` dans Jeedom. Exemples de messages attendus :

```text
Load curve RECENT consumption: ...
Load curve BACKFILL consumption: ...
Load curve BACKFILL skipped (overlaps RECENT): ...
Aucune donnée disponible pour courbe_de_charge_consommation : ...
Prochaine programmation : ...
```

Pour les données journalières, les courbes horaires et les puissances maximales, l'API peut retourner moins de mesures que demandé. Ce n'est pas nécessairement une erreur de communication. Une réponse vide ou incomplète n'implique pas que la mesure existe chez Enedis.

## Développement et contributions

Les modifications sont destinées à être examinées, adaptées et éventuellement proposées au projet amont. Les contributions et signalements de problèmes doivent inclure la version Jeedom, les symptômes, les plages de dates et des journaux expurgés de tout PDL, identifiant ou secret.

Tests de logique disponibles dans `tests/logic_smoke.php` (environnement de simulation, sans connexion à Jeedom). Les tests ne remplacent pas une validation sur un Jeedom réel.

## Licence et attribution

Projet dérivé du plugin Jeedom Enedis ; les droits, crédits et dispositions de licence du projet d'origine restent applicables. Voir les en-têtes des fichiers sources et `plugin_info/info.json` (licence indiquée : AGPL).
