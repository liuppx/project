<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\Project;
use App\Module\Base;
use App\Module\ProjectWorkflow;
use Illuminate\Support\Facades\Request;

class ProjectTemplateController extends AbstractController
{
    /** @api {get} api/project/templates/workflow 获取默认交付工作流 */
    public function workflow()
    {
        User::auth();
        Project::findForDepartmentView((int) Request::input('project_id'));
        return Base::retSuccess('success', ProjectWorkflow::defaults());
    }
}
