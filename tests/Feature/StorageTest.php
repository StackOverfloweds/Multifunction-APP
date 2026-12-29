<?php

namespace Tests\Feature;

use App\Models\FileStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class StorageTest extends GraphQLTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function chunk(array $headers, string $content, int $index, int $total, string $id = 'upload_12345', ?string $folder = null)
    {
        $this->forgetSession();
        $query = 'mutation ($file: Upload!, $id: String!, $i: Int!, $t: Int!, $folder: ID) {
            uploadChunk(file: $file, uploadId: $id, chunkIndex: $i, totalChunks: $t, filename: "Laporan Akhir.txt", folderId: $folder) {
                status missingChunks file { id fileSize originalName } } }';

        return $this->multipartGraphQL(
            ['query' => $query, 'variables' => ['file' => null, 'id' => $id, 'i' => $index, 't' => $total, 'folder' => $folder]],
            ['0' => ['variables.file']],
            ['0' => UploadedFile::fake()->createWithContent('blob', $content)],
            $headers,
        );
    }

    public function test_upload_search_download_and_privacy(): void
    {
        [, $budi] = $this->login();
        [, $ani] = $this->login();
        $this->chunk($budi, 'halo ', 0, 2)->assertJsonPath('data.uploadChunk.missingChunks', [1]);
        // Pengguna lain dengan uploadId yang sama tidak boleh tercampur.
        $this->chunk($ani, 'xxx', 1, 2)->assertJsonPath('data.uploadChunk.missingChunks', [0]);
        $file = $this->chunk($budi, 'dunia', 1, 2)->assertJsonPath('data.uploadChunk.status', 'completed')->json('data.uploadChunk.file');
        $this->assertEquals(10, $file['fileSize']);

        $search = '{ files(search: "laporan") { total data { id owner { username } } } }';
        $this->ask($search, [], $budi)->assertJsonPath('data.files.total', 1);
        $this->ask($search, [], $ani)->assertJsonPath('data.files.total', 0);

        $this->forgetSession();
        $this->assertSame('halo dunia', $this->get("/api/storage/{$file['id']}/download", $budi)->assertOk()->streamedContent());
        $this->forgetSession();
        $this->get("/api/storage/{$file['id']}/download", $ani)->assertForbidden();
    }

    public function test_bad_upload_id_is_rejected(): void
    {
        [, $headers] = $this->login();
        foreach (['../../../../x', 'a/b/c/d/e', 'pendek'] as $id) {
            $this->chunk($headers, 'x', 0, 1, $id)->assertGraphQLErrorMessage('uploadId tidak valid.');
        }
        $this->assertSame(0, FileStorage::count());
    }

    public function test_files_over_two_gigabytes_can_be_listed(): void
    {
        [$user, $headers] = $this->login();
        FileStorage::create(['user_id' => $user->id, 'original_name' => 'a.iso', 'file_path' => 'x', 'mime_type' => 'x', 'file_size' => 5_000_000_000]);
        $this->assertEquals(5_000_000_000, $this->ask('{ files { data { fileSize } } }', [], $headers)->assertGraphQLErrorFree()->json('data.files.data.0.fileSize'));
    }

    public function test_folders(): void
    {
        [, $budi] = $this->login();
        [, $ani] = $this->login();
        [, $admin] = $this->login('admin');
        $inner = $this->ask('mutation { resolveFolderPath(path: "A/B") }', [], $budi)->assertGraphQLErrorFree()->json('data.resolveFolderPath');
        $tree = collect($this->ask('{ folderTree { id parentId name } }', [], $budi)->json('data.folderTree'));
        $outer = $tree->firstWhere('name', 'A')['id'];
        $this->assertSame($outer, $tree->firstWhere('id', $inner)['parentId']);

        $move = 'mutation ($id: ID!, $to: ID) { moveFolder(id: $id, parentId: $to) { id } }';
        $this->ask($move, ['id' => $outer, 'to' => $inner], $budi)->assertJsonPath('data', null);
        $this->ask($move, ['id' => $inner, 'to' => null], $ani)->assertJsonPath('data', null);
        $this->ask($move, ['id' => $inner, 'to' => null], $budi)->assertJsonPath('data.moveFolder.id', $inner);

        $this->chunk($budi, 'x', 0, 1, 'upload_99999', $outer)->assertJsonPath('data.uploadChunk.status', 'completed');
        $delete = 'mutation ($id: ID!) { deleteFolder(id: $id) }';
        $this->ask($delete, ['id' => $outer], $budi)->assertJsonPath('data', null);
        $this->ask($delete, ['id' => $outer], $admin)->assertJsonPath('data.deleteFolder', true);
        $this->assertSame(0, FileStorage::count());
    }
}
