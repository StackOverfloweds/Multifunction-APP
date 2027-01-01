<?php

namespace Tests\Feature;

class GraphQLLimitTest extends GraphQLTestCase
{
    public function test_permintaan_bertingkat_terlalu_dalam_ditolak(): void
    {
        $query = 'id';
        foreach (range(1, 20) as $_) {
            $query = "children { $query }";
        }

        $this->ask("mutation { createFolder(name: \"a\") { $query } }")
            ->assertJsonFragment(['message' => 'Max query depth should be 10 but got 20.']);
    }

    public function test_permintaan_terlalu_banyak_field_ditolak(): void
    {
        $query = implode(' ', array_map(fn ($i) => "a$i: me { id }", range(1, 150)));

        $this->assertStringContainsString('Max query complexity', $this->ask("{ $query }")->json('errors.0.message'));
    }

    public function test_struktur_api_tidak_dibuka(): void
    {
        $this->assertStringContainsString('introspection is not allowed', $this->ask('{ __schema { types { name } } }')->json('errors.0.message'));
    }

    public function test_jumlah_operasi_per_permintaan_dibatasi(): void
    {
        $one = ['query' => '{ me { id } }'];

        $this->postJson('/graphql', array_fill(0, 10, $one))->assertOk()->assertJsonCount(10);
        $this->postJson('/graphql', array_fill(0, 11, $one))->assertStatus(400);
        $this->post('/graphql', ['operations' => json_encode(array_fill(0, 11, $one)), 'map' => '{}'], ['Content-Type' => 'multipart/form-data'])->assertStatus(400);
    }
}
