<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Unit;

use Modules\Forum\Requests\SaveForumGroupRequest;
use Tests\TestCase;

class SaveForumGroupRequestTest extends TestCase
{
    public function test_multipart_boolean_strings_pass_validation(): void
    {
        $request = SaveForumGroupRequest::create('/api/v1/forum/groups/group-id', 'POST', [
            'name' => 'ادارة الموارد البشرية',
            'show_name_in_chat' => 'true',
            'send_permission' => 'all_members',
            'allow_images' => 'true',
            'allow_voice' => 'true',
            'allow_files' => 'true',
            'allow_reactions' => 'true',
            'allow_forward' => 'true',
            'allow_polls' => 'false',
        ]);
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        $data = $request->groupData();
        $this->assertTrue($data['show_name_in_chat']);
        $this->assertTrue($data['allow_images']);
        $this->assertFalse($data['allow_polls']);
    }
}
