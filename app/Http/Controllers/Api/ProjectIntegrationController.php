<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Module\Base;
use App\Module\TaskDeliveryEvidence;
use Illuminate\Support\Facades\Request;

class ProjectIntegrationController extends AbstractController
{
    /** @api {post} api/project/integration/receive 接收签名的 Tester 或 Deployer 证据 */
    public function receive()
    {
        if (strlen(Request::getContent()) > 65536) {
            throw new ApiException('集成事件内容过长');
        }
        return Base::retSuccess('success', TaskDeliveryEvidence::receive(request()));
    }

    /** @api {post} api/project/integration/github 接收 GitHub Webhook 并重新核验 PR 与 CI */
    public function github()
    {
        if (strlen(Request::getContent()) > 1048576) {
            throw new ApiException('集成事件内容过长');
        }
        return Base::retSuccess('success', TaskDeliveryEvidence::githubWebhook(request()));
    }
}
