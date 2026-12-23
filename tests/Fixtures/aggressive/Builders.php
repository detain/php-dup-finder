<?php
namespace Fixtures\Aggressive;

/**
 * E-83 aggressive-mode golden corpus: two retry paths written in
 * deliberately DIFFERENT vocabularies (transport->send/retry vs
 * channel->publish/requeue, lastResult vs lastFault, delivery vs
 * dispatch strings). The mode-3 name stamps minted under
 * Normalizer::$mode='aggressive' equalize the token streams, so the
 * pair welds into one cluster at Jaccard score 1 with every crossed
 * name surfaced as a typed hole (once-193). Bodies stay straight-line
 * so the file yields exactly ONE block cluster — a one-screen golden.
 */
class Mailer
{
    public $transport;

    public function deliver($message, $recipient)
    {
        // E-83 span pad 01 - comments never enter the canonical AST
        // E-83 span pad 02 - comments never enter the canonical AST
        // E-83 span pad 03 - comments never enter the canonical AST
        $status = $this->transport->send($message, $recipient);
        $status = $status ? $this->transport->retry($message, $recipient) : $status;
        $this->lastResult = $status ? null : 'delivery exhausted retries';
        return $status;
    }
}

class Notifier
{
    public $channel;

    public function dispatch($message, $recipient)
    {
        // E-83 span pad 01 - comments never enter the canonical AST
        // E-83 span pad 02 - comments never enter the canonical AST
        // E-83 span pad 03 - comments never enter the canonical AST
        $status = $this->channel->publish($message, $recipient);
        $status = $status ? $this->channel->requeue($message, $recipient) : $status;
        $this->lastFault = $status ? null : 'dispatch exhausted retries';
        return $status;
    }
}
