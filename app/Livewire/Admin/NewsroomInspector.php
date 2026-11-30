<?php

namespace App\Livewire\Admin;

use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;
use MongoDB\BSON\ObjectId;

/**
 * The stored newsroom documents, read straight from MongoDB: one author or desk, and every
 * document on the other side that holds a copy of it. A copy that the source does not link
 * back to is flagged as stale.
 */
class NewsroomInspector extends Component
{
    /** author|desk */
    #[Locked]
    public string $type;

    #[Locked]
    public string $id;

    public function render()
    {
        $database = DB::connection('mongodb')->getDatabase();
        $typeMap = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];
        $refs = ['$in' => [$this->id, new ObjectId($this->id)]];

        if ($this->type === 'author') {
            $document = $database->selectCollection('authors')->findOne(['_id' => new ObjectId($this->id)], $typeMap);
            $fields = ['desk', 'headed_desk', 'website', 'links'];
            $copies = [];
            foreach ($database->selectCollection('desks')->find(['$or' => [['authors.ref_id' => $refs], ['head.ref_id' => $refs]]], $typeMap) as $desk) {
                $deskId = (string) $desk['_id'];
                if (in_array($this->id, array_map(fn (array $mini) => (string) $mini['ref_id'], $desk['authors'] ?? []), true)) {
                    $copies[] = ['owner' => $desk['name'], 'field' => 'authors', 'linked' => (string) ($document['desk']['ref_id'] ?? '') === $deskId];
                }
                if ((string) ($desk['head']['ref_id'] ?? '') === $this->id) {
                    $copies[] = ['owner' => $desk['name'], 'field' => 'head', 'linked' => (string) ($document['headed_desk']['ref_id'] ?? '') === $deskId];
                }
            }
            $profile = $database->selectCollection('author_profiles')->findOne(['author_id' => $this->id], $typeMap);
        } else {
            $document = $database->selectCollection('desks')->findOne(['_id' => new ObjectId($this->id)], $typeMap);
            $fields = ['authors', 'head'];
            $members = array_map(fn (array $mini) => (string) $mini['ref_id'], $document['authors'] ?? []);
            $copies = [];
            foreach ($database->selectCollection('authors')->find(['$or' => [['desk.ref_id' => $refs], ['headed_desk.ref_id' => $refs]]], $typeMap) as $author) {
                $authorId = (string) $author['_id'];
                if ((string) ($author['desk']['ref_id'] ?? '') === $this->id) {
                    $copies[] = ['owner' => $author['name'], 'field' => 'desk', 'linked' => in_array($authorId, $members, true)];
                }
                if ((string) ($author['headed_desk']['ref_id'] ?? '') === $this->id) {
                    $copies[] = ['owner' => $author['name'], 'field' => 'headed_desk', 'linked' => (string) ($document['head']['ref_id'] ?? '') === $authorId];
                }
            }
            $profile = null;
        }

        return view('livewire.admin.newsroom-inspector', [
            'document' => $document,
            'fields' => $fields,
            'copies' => $copies,
            'profile' => $profile,
            'json' => fn (mixed $value) => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
