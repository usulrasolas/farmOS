<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\log\Entity\LogInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Receives rounds that a phone kept until it could reach the server.
 */
class RoundController extends ControllerBase {

  public function __construct(
    protected RoundRecorder $recorder,
  ) {}

  /**
   * Save the round in the request body.
   *
   * The phone deletes its copy only when "saved" is the ID it sent. After a 400
   * or 422 the user has to change the round. After any other answer the phone
   * keeps the round and tries again.
   */
  public function save(Request $request): JsonResponse {
    $round = json_decode($request->getContent(), TRUE);
    if (!is_array($round)) {
      return new JsonResponse(['message' => $this->t('The round could not be read.')], 400);
    }

    // Don't record one user's round under the name of the next user.
    if (($round['uid'] ?? NULL) !== (int) $this->currentUser()->id()) {
      return new JsonResponse(['message' => $this->t('This round was entered by somebody else.')], 403);
    }

    try {
      $logs = $this->recorder->record($round);
    }
    catch (InvalidRoundException $e) {
      return new JsonResponse(['message' => $e->getMessage()], 422);
    }
    return new JsonResponse([
      'saved' => $round['id'],
      'logs' => array_map(fn (LogInterface $log) => [
        'name' => $log->label(),
        'url' => $log->toUrl()->toString(),
      ], $logs),
    ]);
  }

}
