<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

$uri = "mongodb://localhost:27017";
$dbName = "CineMatchDB";
$filmsCol = "$dbName.films";
$usersCol = "$dbName.users";

function sendJson(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function getCurrentUser(): ?array {
    return $_SESSION['cinematch_user'] ?? null;
}

function requireAuth(): array {
    $user = getCurrentUser();
    if (!$user) {
        sendJson(['status' => 'error', 'message' => 'Connexion requise (email et mot de passe).'], 401);
    }
    return $user;
}

function requireAdmin(): array {
    $user = requireAuth();
    if (($user['role'] ?? 'user') !== 'admin') {
        sendJson(['status' => 'error', 'message' => 'Accès réservé à l’administrateur.'], 403);
    }
    return $user;
}

function ensureDefaultAdmin(MongoDB\Driver\Manager $manager, string $usersCol): void {
    $query = new MongoDB\Driver\Query(['email' => 'admin@cinematch.local'], ['limit' => 1]);
    $res = $manager->executeQuery($usersCol, $query)->toArray();
    if (empty($res)) {
        $bulk = new MongoDB\Driver\BulkWrite;
        $bulk->insert([
            'name' => 'Admin CineMatch',
            'email' => 'admin@cinematch.local',
            'password_hash' => password_hash('admin123', PASSWORD_DEFAULT),
            'role' => 'admin',
            'favorites' => []
        ]);
        $manager->executeBulkWrite($usersCol, $bulk);
    }
}

function getUserFavorites(MongoDB\Driver\Manager $manager, string $usersCol, string $userId): array {
    $query = new MongoDB\Driver\Query(['_id' => new MongoDB\BSON\ObjectId($userId)], ['limit' => 1]);
    $res = $manager->executeQuery($usersCol, $query)->toArray();
    if (empty($res)) return [];
    $favs = $res[0]->favorites ?? [];
    return is_array($favs) ? array_map('strval', $favs) : [];
}

function fetchAggregatedFilms(MongoDB\Driver\Manager $manager, string $dbName, array $matchStage = [], int $sortOrder = -1): array {
    $pipeline = [];
    if (!empty($matchStage)) {
        $pipeline[] = ['$match' => (object)$matchStage];
    }

    $pipeline[] = [
        '$addFields' => [
            'ratings_safe' => [
                '$cond' => [
                    'if' => ['$and' => [['$isArray' => '$ratings'], ['$gt' => [['$size' => '$ratings'], 0]]]],
                    'then' => '$ratings',
                    'else' => [['user' => 'Système', 'score' => 0]]
                ]
            ]
        ]
    ];

    $pipeline[] = ['$unwind' => '$ratings_safe'];

    $pipeline[] = [
        '$group' => [
            '_id' => '$_id',
            'title' => ['$first' => '$title'],
            'release_year' => ['$first' => '$release_year'],
            'genres' => ['$first' => '$genres'],
            'director' => ['$first' => '$director'],
            'actors' => ['$first' => '$actors'],
            'poster' => ['$first' => '$poster'],
            'franchise' => ['$first' => '$franchise'],
            'related_titles' => ['$first' => '$related_titles'],
            'raw_ratings' => ['$first' => '$ratings'],
            'raw_avg' => ['$avg' => '$ratings_safe.score']
        ]
    ];

    $pipeline[] = [
        '$addFields' => [
            'rating_count' => [
                '$cond' => [['$isArray' => '$raw_ratings'], ['$size' => '$raw_ratings'], 0]
            ],
            'ratings_list' => [
                '$cond' => [['$isArray' => '$raw_ratings'], '$raw_ratings', []]
            ],
            'average_rating' => ['$round' => ['$raw_avg', 2]]
        ]
    ];

    $pipeline[] = ['$sort' => ['average_rating' => $sortOrder, 'title' => 1]];

    $command = new MongoDB\Driver\Command([
        'aggregate' => 'films',
        'pipeline' => $pipeline,
        'cursor' => new stdClass,
    ]);

    $cursor = $manager->executeCommand($dbName, $command);
    $films = [];
    foreach ($cursor as $doc) {
        $doc->_id = (string)$doc->_id;
        $doc->rating_count = (int)$doc->rating_count;
        unset($doc->raw_ratings);
        $films[] = $doc;
    }
    return $films;
}

try {
    $manager = new MongoDB\Driver\Manager($uri);
    ensureDefaultAdmin($manager, $usersCol);
    $method = $_SERVER['REQUEST_METHOD'];

    // ==================== GET ====================
    if ($method === 'GET') {
        $action = $_GET['action'] ?? 'films';

        if ($action === 'me') {
            $user = getCurrentUser();
            if (!$user) {
                sendJson(['status' => 'success', 'user' => null]);
            }
            $user['favorites'] = getUserFavorites($manager, $usersCol, $user['_id']);
            $_SESSION['cinematch_user'] = $user;
            sendJson(['status' => 'success', 'user' => $user]);
        }

        if ($action === 'recommendations') {
            $user = requireAuth();
            $favIds = getUserFavorites($manager, $usersCol, $user['_id']);
            if (empty($favIds)) {
                sendJson(['status' => 'success', 'data' => []]);
            }

            $allFilms = fetchAggregatedFilms($manager, $dbName);
            $favFilms = array_filter($allFilms, fn($f) => in_array($f->_id, $favIds, true));

            $recs = [];
            foreach ($allFilms as $candidate) {
                if (in_array($candidate->_id, $favIds, true)) {
                    continue;
                }

                $score = 0;
                $reasons = [];

                foreach ($favFilms as $fav) {
                    if (!empty($fav->franchise) && !empty($candidate->franchise) &&
                        strcasecmp($fav->franchise, $candidate->franchise) === 0) {
                        $score += 10;
                        $reasons[] = "Suite / Saga : {$fav->franchise}";
                    }

                    $favRelated = is_array($fav->related_titles ?? null) ? $fav->related_titles : [];
                    foreach ($favRelated as $rt) {
                        if (strcasecmp($rt, $candidate->title) === 0) {
                            $score += 8;
                            $reasons[] = "Lié à {$fav->title}";
                        }
                    }

                    if (!empty($fav->director) && !empty($candidate->director) &&
                        strcasecmp($fav->director, $candidate->director) === 0) {
                        $score += 5;
                        $reasons[] = "Réalisateur : {$fav->director}";
                    }

                    $favGenres = is_array($fav->genres ?? null) ? $fav->genres : [];
                    $candGenres = is_array($candidate->genres ?? null) ? $candidate->genres : [];
                    $commonGenres = array_intersect($favGenres, $candGenres);
                    if (!empty($commonGenres)) {
                        $score += count($commonGenres) * 2;
                        $reasons[] = "Genres : " . implode(', ', $commonGenres);
                    }
                }

                if ($score > 0) {
                    $candidate->rec_score = $score;
                    $candidate->rec_reason = array_values(array_unique($reasons))[0];
                    $recs[] = $candidate;
                }
            }

            usort($recs, fn($a, $b) => $b->rec_score <=> $a->rec_score);
            sendJson(['status' => 'success', 'data' => array_slice($recs, 0, 6)]);
        }

        $genre = trim($_GET['genre'] ?? '');
        $minYear = isset($_GET['min_year']) && $_GET['min_year'] !== '' ? (int)$_GET['min_year'] : 0;
        $search = trim($_GET['search'] ?? '');
        $sortOrder = (($_GET['sort'] ?? 'desc') === 'asc') ? 1 : -1;

        $matchStage = [];
        if ($genre !== '') $matchStage['genres'] = $genre;
        if ($minYear > 0) $matchStage['release_year'] = ['$gte' => $minYear];
        if ($search !== '') $matchStage['title'] = new MongoDB\BSON\Regex($search, 'i');

        $films = fetchAggregatedFilms($manager, $dbName, $matchStage, $sortOrder);
        sendJson(['status' => 'success', 'data' => $films]);
    }

    // ==================== POST ====================
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $action = $input['action'] ?? '';

        if ($action === 'register') {
            $name = trim($input['name'] ?? '');
            $email = strtolower(trim($input['email'] ?? ''));
            $password = (string)($input['password'] ?? '');

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 4) {
                sendJson(['status' => 'error', 'message' => 'Nom, email valide et mot de passe (min. 4 caractères) requis.'], 400);
            }

            $check = new MongoDB\Driver\Query(['email' => $email], ['limit' => 1]);
            if (!empty($manager->executeQuery($usersCol, $check)->toArray())) {
                sendJson(['status' => 'error', 'message' => 'Cet email existe déjà.'], 409);
            }

            $bulk = new MongoDB\Driver\BulkWrite;
            $insertedId = $bulk->insert([
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'user',
                'favorites' => []
            ]);
            $manager->executeBulkWrite($usersCol, $bulk);

            $_SESSION['cinematch_user'] = [
                '_id' => (string)$insertedId,
                'name' => $name,
                'email' => $email,
                'role' => 'user',
                'favorites' => []
            ];
            sendJson(['status' => 'success', 'message' => 'Compte créé.', 'user' => $_SESSION['cinematch_user']]);
        }

        if ($action === 'login') {
            $email = strtolower(trim($input['email'] ?? ''));
            $password = (string)($input['password'] ?? '');

            $query = new MongoDB\Driver\Query(['email' => $email], ['limit' => 1]);
            $res = $manager->executeQuery($usersCol, $query)->toArray();

            if (empty($res) || !password_verify($password, $res[0]->password_hash)) {
                sendJson(['status' => 'error', 'message' => 'Email ou mot de passe incorrect.'], 401);
            }

            $u = $res[0];
            $favs = is_array($u->favorites ?? null) ? array_map('strval', $u->favorites) : [];
            $_SESSION['cinematch_user'] = [
                '_id' => (string)$u->_id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role ?? 'user',
                'favorites' => $favs
            ];
            sendJson(['status' => 'success', 'message' => 'Connexion réussie.', 'user' => $_SESSION['cinematch_user']]);
        }

        if ($action === 'logout') {
            session_destroy();
            sendJson(['status' => 'success', 'message' => 'Déconnecté.']);
        }

        if ($action === 'toggle_favorite') {
            $user = requireAuth();
            $filmId = $input['film_id'] ?? '';
            if ($filmId === '') sendJson(['status' => 'error', 'message' => 'ID film manquant.'], 400);

            $favs = getUserFavorites($manager, $usersCol, $user['_id']);
            $bulk = new MongoDB\Driver\BulkWrite;

            if (in_array($filmId, $favs, true)) {
                $bulk->update(['_id' => new MongoDB\BSON\ObjectId($user['_id'])], ['$pull' => ['favorites' => $filmId]]);
                $isFav = false;
            } else {
                $bulk->update(['_id' => new MongoDB\BSON\ObjectId($user['_id'])], ['$addToSet' => ['favorites' => $filmId]]);
                $isFav = true;
            }
            $manager->executeBulkWrite($usersCol, $bulk);

            $_SESSION['cinematch_user']['favorites'] = getUserFavorites($manager, $usersCol, $user['_id']);
            sendJson(['status' => 'success', 'is_favorite' => $isFav, 'favorites' => $_SESSION['cinematch_user']['favorites']]);
        }

        if ($action === 'rate') {
            $user = requireAuth();
            $filmId = $input['film_id'] ?? '';
            $score = (int)($input['score'] ?? 0);

            if ($filmId === '' || $score < 1 || $score > 5) {
                sendJson(['status' => 'error', 'message' => 'Note invalide (1 à 5).'], 400);
            }

            $objectId = new MongoDB\BSON\ObjectId($filmId);
            $query = new MongoDB\Driver\Query(
                ['_id' => $objectId, 'ratings.email' => $user['email']],
                ['projection' => ['_id' => 1]]
            );
            $existing = $manager->executeQuery($filmsCol, $query)->toArray();

            $bulk = new MongoDB\Driver\BulkWrite;
            if (!empty($existing)) {
                $bulk->update(
                    ['_id' => $objectId],
                    ['$set' => ['ratings.$[elem].score' => $score, 'ratings.$[elem].user' => $user['name']]],
                    ['arrayFilters' => [['elem.email' => $user['email']]]]
                );
            } else {
                $bulk->update(
                    ['_id' => $objectId],
                    ['$push' => ['ratings' => ['user' => $user['name'], 'email' => $user['email'], 'score' => $score]]]
                );
            }
            $manager->executeBulkWrite($filmsCol, $bulk);
            sendJson(['status' => 'success', 'message' => "Note enregistrée ($score/5)."]);
        }

        if ($action === 'create_film' || $action === 'update_film') {
            requireAdmin();
            $title = trim($input['title'] ?? '');
            $releaseYear = (int)($input['release_year'] ?? 0);
            $director = trim($input['director'] ?? '');
            $poster = trim($input['poster'] ?? '');
            $franchise = trim($input['franchise'] ?? '');

            $genres = is_string($input['genres'] ?? '')
                ? array_values(array_filter(array_map('trim', explode(',', $input['genres']))))
                : ($input['genres'] ?? []);
            $actors = is_string($input['actors'] ?? '')
                ? array_values(array_filter(array_map('trim', explode(',', $input['actors']))))
                : ($input['actors'] ?? []);
            $related = is_string($input['related_titles'] ?? '')
                ? array_values(array_filter(array_map('trim', explode(',', $input['related_titles']))))
                : ($input['related_titles'] ?? []);

            if ($title === '' || $releaseYear < 1880 || $releaseYear > 2100 || $director === '' || empty($genres)) {
                sendJson(['status' => 'error', 'message' => 'Titre, année, réalisateur et genres requis.'], 400);
            }
            if ($poster === '') {
                $poster = 'images/' . trim(strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $title)), '_') . '.jpg';
            }

            $bulk = new MongoDB\Driver\BulkWrite;
            if ($action === 'create_film') {
                $initialScore = max(1, min(5, (int)($input['initial_score'] ?? 4)));
                $bulk->insert([
                    'title' => $title,
                    'release_year' => $releaseYear,
                    'genres' => $genres,
                    'director' => $director,
                    'actors' => $actors,
                    'poster' => $poster,
                    'franchise' => $franchise,
                    'related_titles' => $related,
                    'ratings' => [['user' => 'Admin CineMatch', 'email' => 'admin@cinematch.local', 'score' => $initialScore]]
                ]);
                $manager->executeBulkWrite($filmsCol, $bulk);
                sendJson(['status' => 'success', 'message' => 'Film ajouté.']);
            } else {
                $filmId = $input['film_id'] ?? '';
                if ($filmId === '') sendJson(['status' => 'error', 'message' => 'ID film manquant.'], 400);
                $bulk->update(
                    ['_id' => new MongoDB\BSON\ObjectId($filmId)],
                    ['$set' => [
                        'title' => $title,
                        'release_year' => $releaseYear,
                        'genres' => $genres,
                        'director' => $director,
                        'actors' => $actors,
                        'poster' => $poster,
                        'franchise' => $franchise,
                        'related_titles' => $related
                    ]]
                );
                $manager->executeBulkWrite($filmsCol, $bulk);
                sendJson(['status' => 'success', 'message' => 'Film modifié.']);
            }
        }

        sendJson(['status' => 'error', 'message' => 'Action non reconnue.'], 400);
    }

    // ==================== DELETE (Admin) ====================
    if ($method === 'DELETE') {
        requireAdmin();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $filmId = $input['film_id'] ?? '';
        if ($filmId === '') sendJson(['status' => 'error', 'message' => 'ID film manquant.'], 400);

        $bulk = new MongoDB\Driver\BulkWrite;
        $bulk->delete(['_id' => new MongoDB\BSON\ObjectId($filmId)], ['limit' => 1]);
        $manager->executeBulkWrite($filmsCol, $bulk);
        sendJson(['status' => 'success', 'message' => 'Film supprimé.']);
    }

} catch (Exception $e) {
    sendJson(['status' => 'error', 'message' => $e->getMessage()], 500);
}