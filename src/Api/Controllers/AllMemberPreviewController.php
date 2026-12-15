<?php
/*
 * This file is part of flatrate/flarum-live-chat
 */

namespace FlatRate\LiveChat\Api\Controllers;

use FlatRate\LiveChat\Auth\AllMemberPreviewPolicy;
use FlatRate\LiveChat\Auth\ChatAuthorization;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * POST /api/flatrate-live-chat/admin/all-member-preview
 *
 * Owner/admin-only control for the persistent all-member Live Chat preview.
 * Body: { "enabled": true|false }.
 * Performs an atomic, fail-closed transition of the preview flag and General
 * operational baseline while preserving General master as an emergency stop.
 */
class AllMemberPreviewController implements RequestHandlerInterface
{
    public function __construct(
        private ChatAuthorization $auth,
        private AllMemberPreviewPolicy $policy
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = RequestUtil::getActor($request);

        try {
            $this->auth->assertAdmin($actor);
        } catch (PermissionDeniedException $e) {
            return new JsonResponse(
                ['errors' => [['status' => '403', 'code' => 'permission_denied']]],
                403,
                $headers
            );
        }

        $body = $request->getParsedBody();
        if (!is_array($body) || !array_key_exists('enabled', $body) || !is_bool($body['enabled'])) {
            return new JsonResponse(
                ['errors' => [['status' => '400', 'code' => 'invalid_parameters', 'detail' => 'Boolean enabled field is required.']]],
                400,
                $headers
            );
        }

        $state = $this->policy->transition($body['enabled']);

        return new JsonResponse(
            array_merge(['ok' => true], $state),
            200,
            $headers
        );
    }
}
