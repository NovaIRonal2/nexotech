<?php

namespace Drupal\nexotech\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Site\Settings;
use Drupal\nexotech\Catalog;
use Drupal\nexotech\Nova;
use GuzzleHttp\ClientInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Endpoint del chatbot Nova: Drupal -> n8n (webhook) -> Groq.
 */
class ChatController extends ControllerBase {

  public function __construct(
    protected ClientInterface $httpClient,
    protected FloodInterface $flood,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('http_client'), $container->get('flood'));
  }

  public function send(Request $request): JsonResponse {
    if (!$this->flood->isAllowed('nexotech.chat', 20, 60)) {
      return new JsonResponse(['error' => 'Demasiadas consultas. Espera un momento.'], 429);
    }
    $this->flood->register('nexotech.chat', 60);

    $data = json_decode($request->getContent(), TRUE);
    $message = is_array($data) ? trim((string) ($data['message'] ?? '')) : '';
    if ($message === '') {
      return new JsonResponse(['error' => 'Mensaje vacío.'], 400);
    }
    $message = mb_substr($message, 0, 800);

    if (($answer = Nova::answer($message)) !== NULL) {
      return new JsonResponse(['reply' => $answer]);
    }

    $url = Settings::get('nexotech_n8n_url', 'http://127.0.0.1:5678/webhook/nova-chat');
    try {
      $res = $this->httpClient->request('POST', $url, [
        'json' => [
          'message' => Nova::withHistory($message, $data['history'] ?? []),
          'catalog' => Nova::INFO . "\nCATÁLOGO:\n" . Catalog::text(),
        ],
        'timeout' => 35,
        'http_errors' => FALSE,
      ]);
      $body = json_decode((string) $res->getBody(), TRUE);
      if ($res->getStatusCode() === 200 && !empty($body['reply'])) {
        return new JsonResponse(['reply' => Nova::clean((string) $body['reply'])]);
      }
      \Drupal::logger('nexotech')->error('n8n respondió @code', ['@code' => $res->getStatusCode()]);
    }
    catch (\Throwable $e) {
      \Drupal::logger('nexotech')->error('Error llamando a n8n: @m', ['@m' => $e->getMessage()]);
    }
    return new JsonResponse(['error' => 'Nova no está disponible en este momento.'], 502);
  }

}
