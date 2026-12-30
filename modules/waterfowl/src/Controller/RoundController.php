<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\Core\Utility\Error;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\MoveRecorder;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\RoundSummary;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\log\Entity\LogInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Receives entries that a phone kept until it could reach the server.
 */
class RoundController extends ControllerBase {

  public function __construct(
    protected RoundRecorder $recorder,
    protected IncubationRecorder $incubationRecorder,
    protected BirdRecorder $birdRecorder,
    protected MedicineRecorder $medicineRecorder,
    protected SaleRecorder $saleRecorder,
    protected MoveRecorder $moveRecorder,
    protected PurchaseRecorder $purchaseRecorder,
    protected RoundSummary $summary,
  ) {}

  /**
   * Save the daily round in the request body.
   *
   * The answer also has what was saved today, for a page that stays open.
   */
  public function save(Request $request): JsonResponse {
    return $this->receive($request, $this->recorder->record(...), fn () => ['today' => (object) ($this->summary->today() + $this->summary->averages())]);
  }

  /**
   * Save the incubation entry in the request body.
   */
  public function saveIncubation(Request $request): JsonResponse {
    return $this->receive($request, $this->incubationRecorder->record(...));
  }

  /**
   * Save the birds entry or the band check in the request body.
   */
  public function saveBirds(Request $request): JsonResponse {
    return $this->receive($request, $this->birdRecorder->record(...));
  }

  /**
   * Save the medicine entry in the request body.
   */
  public function saveMedicine(Request $request): JsonResponse {
    return $this->receive($request, $this->medicineRecorder->record(...));
  }

  /**
   * Save the sales in the request body.
   */
  public function saveSales(Request $request): JsonResponse {
    return $this->receive($request, $this->saleRecorder->record(...));
  }

  /**
   * Save the move in the request body.
   */
  public function saveMove(Request $request): JsonResponse {
    return $this->receive($request, $this->moveRecorder->record(...));
  }

  /**
   * Save the purchases in the request body.
   */
  public function savePurchases(Request $request): JsonResponse {
    return $this->receive($request, $this->purchaseRecorder->record(...));
  }

  /**
   * Save the request body.
   *
   * The phone deletes its copy only when "saved" is the ID it sent. After a 400
   * or 422 the user has to change the entry. After any other answer the phone
   * keeps the entry and tries again.
   */
  protected function receive(Request $request, callable $record, ?callable $more = NULL): JsonResponse {
    $round = json_decode($request->getContent(), TRUE);
    if (!is_array($round)) {
      return new JsonResponse(['message' => $this->t('The round could not be read.')], 400);
    }

    // Don't record one user's round under the name of the next user.
    if (($round['uid'] ?? NULL) !== (int) $this->currentUser()->id()) {
      return new JsonResponse(['message' => $this->t('This round was entered by somebody else.')], 403);
    }

    try {
      $logs = $record($round);
    }
    catch (InvalidRoundException $e) {
      return new JsonResponse(['message' => $e->getMessage()], 422);
    }
    catch (EntityMalformedException $e) {
      // Sending it again can't help, and would hold up every later entry.
      Error::logException($this->getLogger('farm_waterfowl'), $e);
      return new JsonResponse(['message' => $this->t('Something in this entry can’t be saved. Check the numbers and dates.')], 422);
    }
    return new JsonResponse([
      'saved' => $round['id'],
      'logs' => array_map(fn (LogInterface $log) => [
        'name' => $log->label(),
        'url' => $log->toUrl()->toString(),
      ], $logs),
    ] + ($more ? $more() : []));
  }

}
