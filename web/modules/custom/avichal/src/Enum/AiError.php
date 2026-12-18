<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Why an AI request could not be made or finished.
 */
enum AiError: string {

  case Disabled = 'disabled';
  case DailyLimit = 'daily_limit';
  case KeyMissing = 'key_missing';
  case KeyRejected = 'key_rejected';
  case Billing = 'billing';
  case Busy = 'busy';
  case Connection = 'connection';
  case Rejected = 'rejected';
  case Refused = 'refused';
  case CutOff = 'cut_off';
  case InvalidResult = 'invalid_result';
  case SubjectMissing = 'subject_missing';
  case Interrupted = 'interrupted';
  case Expired = 'expired';

  /**
   * Returns the explanation shown to users.
   */
  public function message(): TranslatableMarkup {
    return match ($this) {
      self::Disabled => new TranslatableMarkup('The AI mentor is turned off on this site. Everything else in Avichal works without it.'),
      self::DailyLimit => new TranslatableMarkup('You have used all your AI requests for today. You can continue on your own, or ask again tomorrow.'),
      self::KeyMissing, self::KeyRejected, self::Billing, self::Rejected => new TranslatableMarkup('The AI mentor is not available, because its setup needs attention from the administrator. You can continue without it.'),
      self::Busy => new TranslatableMarkup('The AI mentor is very busy right now. Please try again in a few minutes.'),
      self::Connection => new TranslatableMarkup('The AI mentor could not be reached. Please check the internet connection and try again.'),
      self::Refused => new TranslatableMarkup('The AI mentor cannot help with this request. Try describing it differently, or continue on your own.'),
      self::CutOff => new TranslatableMarkup('The answer was too long and is incomplete, so it was not saved. Try again with a smaller request.'),
      self::InvalidResult => new TranslatableMarkup('The AI mentor gave an answer that cannot be used. Please try again.'),
      self::SubjectMissing => new TranslatableMarkup('The item this request was about no longer exists.'),
      self::Interrupted => new TranslatableMarkup('The request was not finished in time. Please try again.'),
      self::Expired => new TranslatableMarkup('This suggestion is too old and was removed. You can ask for a new one.'),
    };
  }

  /**
   * Returns what the administrator should do, or NULL if nothing.
   */
  public function adminMessage(): ?TranslatableMarkup {
    return match ($this) {
      self::KeyMissing => new TranslatableMarkup('The queue worker has no Claude API key. Check ANTHROPIC_API_KEY in its environment file.'),
      self::KeyRejected => new TranslatableMarkup('Claude did not accept the API key. Check that it is correct and still active.'),
      self::Billing => new TranslatableMarkup('The Claude account has no credit left or has reached its spending limit.'),
      self::Rejected => new TranslatableMarkup('Claude rejected the last request. See the log for the reason, and check the selected model.'),
      default => NULL,
    };
  }

}
