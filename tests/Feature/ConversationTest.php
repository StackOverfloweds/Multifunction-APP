<?php

namespace Tests\Feature;

use App\Ai\Agents\AiEngineerAgent;

class ConversationTest extends GraphQLTestCase
{
    public function test_start_send_list_and_delete(): void
    {
        AiEngineerAgent::fake(['Halo juga']);
        [, $budi] = $this->login();
        [, $ani] = $this->login();
        $id = $this->ask('mutation { startConversation { id title } }', [], $budi)->assertGraphQLErrorFree()->json('data.startConversation.id');
        $url = "/api/ai-engineer/conversations/{$id}/send";

        $this->forgetSession();
        $this->postJson($url, ['message' => 'Halo'], $ani)->assertForbidden();
        $this->forgetSession();
        $stream = $this->postJson($url, ['message' => "Apa  itu\nRAID?"], $budi)->assertOk()->streamedContent();
        $this->assertStringContainsString('text-delta', $stream);

        $find = 'query ($id: ID!) { conversation(id: $id) { title messages { role content } } }';
        $this->ask($find, ['id' => $id], $budi)
            ->assertJsonPath('data.conversation.title', 'Apa itu RAID?')
            ->assertJsonPath('data.conversation.messages.*.role', ['user', 'assistant'])
            ->assertJsonPath('data.conversation.messages.1.content', 'Halo juga');
        $this->ask($find, ['id' => $id], $ani)->assertJsonPath('data.conversation', null);

        $delete = 'mutation ($id: ID!) { deleteConversation(id: $id) }';
        $this->ask($delete, ['id' => $id], $ani)->assertJsonPath('data', null);
        $this->ask($delete, ['id' => $id], $budi)->assertJsonPath('data.deleteConversation', true);
        $this->ask('{ conversations { id } }', [], $budi)->assertJsonPath('data.conversations', []);
    }
}
