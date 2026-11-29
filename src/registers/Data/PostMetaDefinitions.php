<?php 

namespace MM\Meros\Registers\Data;

use Illuminate\Support\Collection;
use MM\Meros\Contracts\Register;
use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;

use MM\Meros\Contracts\Registers\RegistrarMaker;
use MM\Meros\Contracts\Registers\Concerns\IsRegistrarMaker;

use MM\Meros\Facades\Data\PostMetaDefinitions as PostMetaDefinitionsFacade;

class PostMetaDefinitions extends Register implements RegistrarMaker {
    use IsRegistrarMaker;

    protected function configure(): void {
        $this->private(true);
        $this->contract(PostMeta::class);
        $this->facade(PostMetaDefinitionsFacade::class);
    }

    /**
     * Retrieves the checked-out provider's API-exposable post meta definitions.
     *
     * @param PostMetaContainer|null $container Optionally restrict results to this container.
     * @return Collection<PostMeta>
     */
    public function forMerosRest(?PostMetaContainer $container = null): Collection {
        $items = $container?->getItems();
        return $this->all()->filter(
            fn (PostMeta $item): bool => $item->isShownInMerosRest()
                && ($items === null || in_array($item, $items, true))
        )->values();
    }
}