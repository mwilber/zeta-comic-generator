<?php
// Offline checks: no API requests or credentials required.
define('GOOGLE_KEY', 'test-key');
require_once __DIR__ . '/../api/models/gemthink.php';
require_once __DIR__ . '/../api/models/nanobanana.php';
function verifyGemini($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$model = new ModelGemini();
verifyGemini($model->modelName === 'gemini-4-hydrogen', 'Fast text model');
verifyGemini((new ModelGemThink())->modelName === 'gemini-4-carbon', 'Reasoning model');
verifyGemini((new ModelNanoBanana())->modelName === 'gemini-nano-banana-2.1', 'Image model');
$build = new ReflectionMethod(ModelGemini::class, 'buildRequestBody');
$build->setAccessible(true);
$body = $build->invoke($model, [
    (object)['role' => 'system', 'content' => 'Return JSON'],
    (object)['role' => 'user', 'content' => 'A comic'],
]);
verifyGemini($body->system_instruction['parts'][0]['text'] === 'Return JSON', 'System instruction');
verifyGemini($body->generationConfig['response_mime_type'] === 'application/json', 'JSON mode');
$parse = new ReflectionMethod(ModelGemini::class, 'processResponse');
$parse->setAccessible(true);
$response = (object)[
    'candidates' => [(object)['content' => (object)['parts' => [
        (object)['thought' => true, 'text' => 'Private reasoning'],
        (object)['text' => json_encode(['title' => 'JSON and json', 'dialog' => "First\nSecond"])],
    ]]]],
    'usageMetadata' => (object)['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'thoughtsTokenCount' => 7],
];
$result = $parse->invoke($model, $response);
verifyGemini($result->json->title === 'JSON and json', 'JSON text preserved');
verifyGemini($result->json->dialog === "First\nSecond", 'Escaped newline preserved');
verifyGemini($result->tokens['candidates_token_count'] === 12, 'Thinking usage counted');
echo "Gemini model checks passed.\n";
