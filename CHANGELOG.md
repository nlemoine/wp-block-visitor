# Changelog

## 0.1.0 (2026-12-09)


### ⚠ BREAKING CHANGES

* refuse a node returned from a hook when the tree already holds it elsewhere
* name the public parameters the way named arguments will read them
* refuse a parsed block array that has no blockName key
* rename clearContent() to clearInnerContent()
* refuse markup holding more than one block in createFromString()
* have traverse() take a document only, and add traverseChildren() for a node
* make createRoot() the only way to get a document root
* take both sides in wrapInnerContent() instead of guessing the closing tags
* close the duplication, placement and atomicity holes found in review, and bound the nesting depth
* classes implementing BlockVisitorInterface directly must add beforeTraverse() and afterTraverse(); subclasses of AbstractBlockVisitor are unaffected.
* the innerHTML parameter of the BlockNode constructor is removed; the signature is now ($blockName, $attrs, $innerBlocks, $innerContent). Passing a node that already has a parent to the constructor or to create() now takes it away from that parent.
* the $parent parameter of the constructor, create() and createFromString() is removed, since it set a parent that did not list the node. Attach nodes with the child mutators instead. Listing the same node twice in one parent now throws a LogicException.
* php-parser style visitor protocol, innerContent-safe child primitives, QA tooling

### Features

* Add `setInnerContent` and `clearAttributes`  methods ([4e8ffa7](https://github.com/nlemoine/wp-block-visitor/commit/4e8ffa78a3a25d21458ee229a46ad9836be4deed))
* Add addClassName/removeClassName methods ([a61679c](https://github.com/nlemoine/wp-block-visitor/commit/a61679ce974a0674f7dc91b4f5a7d5c33533dde9))
* add removeInnerBlock() and isFreeform() ([462daa7](https://github.com/nlemoine/wp-block-visitor/commit/462daa7ade0b2621f744c7467f26ca167f815d9d))
* call beforeTraverse() and afterTraverse() around each visitor's pass ([0b11aa4](https://github.com/nlemoine/wp-block-visitor/commit/0b11aa42c1f90f8f5cd74cc9ebcbba9fa3f135e2))
* **examples:** collect attachment IDs to prime the post cache in one query ([f0508fa](https://github.com/nlemoine/wp-block-visitor/commit/f0508fa6e3178067f4b210775f7d76e2fb8f873f))
* First commit ([b948ed5](https://github.com/nlemoine/wp-block-visitor/commit/b948ed57e2e9bd2eed1dbdc3b5bad3b0096ec46f))
* have traverse() take a document only, and add traverseChildren() for a node ([ef5bfcc](https://github.com/nlemoine/wp-block-visitor/commit/ef5bfcc1279600c2c37c6c0d94e4ba8c390b8eac))
* Initial release ([9b13862](https://github.com/nlemoine/wp-block-visitor/commit/9b13862ee5f3530003a8657078603fbba5569b0b))
* make createRoot() the only way to get a document root ([2093db0](https://github.com/nlemoine/wp-block-visitor/commit/2093db01792c87efbafdfafaf845427d1be8b464))
* mark every exception the library throws with ExceptionInterface ([054ada8](https://github.com/nlemoine/wp-block-visitor/commit/054ada8a4d60582f33cd0f1be3e37281c5089cec))
* php-parser style visitor protocol, innerContent-safe child primitives, QA tooling ([c607fb6](https://github.com/nlemoine/wp-block-visitor/commit/c607fb6406ea4d1619062083b078bd46a6ac44f4))
* refuse markup holding more than one block in createFromString() ([644edbb](https://github.com/nlemoine/wp-block-visitor/commit/644edbbf16cef8719f79175b9c4d578eacd46199))
* take both sides in wrapInnerContent() instead of guessing the closing tags ([8cc6d1b](https://github.com/nlemoine/wp-block-visitor/commit/8cc6d1b33072ff7a88d3b142ee470d601e94330c))


### Bug Fixes

* accept the array parse_blocks() returns where a list of blocks is taken ([59779ed](https://github.com/nlemoine/wp-block-visitor/commit/59779edd0a61e335db1331ae5fd91c74a323c299))
* catch every change to an ancestor's children and reject returned siblings ([71e68ed](https://github.com/nlemoine/wp-block-visitor/commit/71e68edc6ceb112fcc2aabf85b3db8c1a4356d78))
* check a move out of a locked parent, and every node in a batch, before changing anything ([44ac48c](https://github.com/nlemoine/wp-block-visitor/commit/44ac48c96a0e2ece6299e63719e1c826bcecb8a9))
* check every parsed array of a list before building any of its nodes ([bdb005f](https://github.com/nlemoine/wp-block-visitor/commit/bdb005f69aa6e2ba7ca0f29c3657d3b19d9410a4))
* close the cycle, delimiter and placement holes found in review; make wide-parent mutation linear ([d56ea8f](https://github.com/nlemoine/wp-block-visitor/commit/d56ea8faac8a9c3653cd98cac58704562b3b4774))
* close the duplication, placement and atomicity holes found in review, and bound the nesting depth ([381f1bb](https://github.com/nlemoine/wp-block-visitor/commit/381f1bbc98d235a3fc23813afbdf588b26926681))
* Content normalization ([271ad07](https://github.com/nlemoine/wp-block-visitor/commit/271ad0726bc5cc684990bedcb2f4db74fff37ad7))
* copy the content chunks of an unserialized node by value ([85a2e7a](https://github.com/nlemoine/wp-block-visitor/commit/85a2e7a891ca5045db17f26f7ae95f0ca5aa4bfe))
* copy the whole subtree when cloning a BlockNode ([95c61f0](https://github.com/nlemoine/wp-block-visitor/commit/95c61f0a8c248b3a5bc782f2f112308ab92b519f))
* count the depth limit from the block itself at every entry point ([9414462](https://github.com/nlemoine/wp-block-visitor/commit/9414462781febfc5b99224e558fe1255cf00eded))
* derive innerHTML, move constructor children, one separator rule ([1562cdc](https://github.com/nlemoine/wp-block-visitor/commit/1562cdc26d30be4d1a3b49f8af1064b283e3ff80))
* end an open paragraph on a block-level opener, and read a trailing slash on a div as its opening ([3bf7bc1](https://github.com/nlemoine/wp-block-visitor/commit/3bf7bc157c9cdd10085b068aef306e78ee069f2b))
* honor the self-closing slash only inside SVG and MathML when wrapping content ([0f653bc](https://github.com/nlemoine/wp-block-visitor/commit/0f653bcc6e9eca5495a599160e2c17e9c5534440))
* insert into the inner element of an empty cover, media-text or legacy group ([3bb2455](https://github.com/nlemoine/wp-block-visitor/commit/3bb2455fa5ba215756d2c28fdf993ce146769ad1))
* keep a lone chunk alone when wrapping the content of a node without children ([5e930b8](https://github.com/nlemoine/wp-block-visitor/commit/5e930b85ce9259a685c998763ae3bb1e30764dfd))
* keep a node with its parent when a wrapper built from a hook is not returned ([34a517e](https://github.com/nlemoine/wp-block-visitor/commit/34a517e04c55e789ccb5f631972752593b5f9f85))
* keep a node wrapped from a hook with its parent until the traverser swaps the wrapper in ([4adca99](https://github.com/nlemoine/wp-block-visitor/commit/4adca992009f762e7ea5cdff5ae034587678e851))
* keep an attribute renamed to the same numeric name ([2255610](https://github.com/nlemoine/wp-block-visitor/commit/2255610a953a23047ee271fe378e5ae4043f06ed))
* keep inserted blocks inside a container the parser left empty ([fa58a9b](https://github.com/nlemoine/wp-block-visitor/commit/fa58a9b6c3d33d94c335c9ccae8c26728bb7bcea))
* keep the attribute when renameAttribute() is given the same name twice ([6f06222](https://github.com/nlemoine/wp-block-visitor/commit/6f062225f761ac9ee3de2aa75c93ae319ecd9608))
* lay out appended or prepended blocks holding every child like setInnerBlocks() ([9b6812a](https://github.com/nlemoine/wp-block-visitor/commit/9b6812ae6442a53c28fa58e10bbd9a39549bc32b))
* lay the children out on the content as it was when an own child is nested in a parsed array ([ae0f055](https://github.com/nlemoine/wp-block-visitor/commit/ae0f0551232c0f28639dae2c334c990f6116b81e))
* leave the className attribute untouched when a class is already present or absent ([c22a537](https://github.com/nlemoine/wp-block-visitor/commit/c22a5374eac93242830d92ba78050fa6385fb3f9))
* let a read-only nested traversal of a locked ancestor finish ([c1a7198](https://github.com/nlemoine/wp-block-visitor/commit/c1a71988aa189574f5ecb73a36f2313763335059))
* let a traverser and a locked node survive serialization ([72c5c81](https://github.com/nlemoine/wp-block-visitor/commit/72c5c819fb7629874d2c83b8e3909e77034bd609))
* lock an ancestor's children while visiting them, so a bad mutation fails at its call ([f6ada55](https://github.com/nlemoine/wp-block-visitor/commit/f6ada55b8f55bf7f96fbf40c17379727f97c2fba))
* make wrap() take the child's place itself, and reject a wrapped sibling left in its list ([a136e44](https://github.com/nlemoine/wp-block-visitor/commit/a136e447935b2a024e4a8d4a5790ccfa384170bb))
* name the visitor and the hook when a returned value is refused ([6d7305f](https://github.com/nlemoine/wp-block-visitor/commit/6d7305f963b385a5b1fece3a29c8bd80d4286ce3))
* never add a separator chunk at the root of a document ([2ee02f5](https://github.com/nlemoine/wp-block-visitor/commit/2ee02f52cd86c9ac0c47f52f19bfdc1beb5d6255))
* put children in the last empty div of a container, and skip raw text elements ([0730617](https://github.com/nlemoine/wp-block-visitor/commit/073061707def835a3aec38eaf254c5f3e370956b))
* quote at most 64 escaped bytes of a refused block name ([392a16f](https://github.com/nlemoine/wp-block-visitor/commit/392a16fc3c3a293d51e595aa1627e642b6ce1a38))
* read the separator and the empty state before moving own children ([9cfeb91](https://github.com/nlemoine/wp-block-visitor/commit/9cfeb913b6a819f67e324a6101f48d84a7ac7e8e))
* refuse a kept wrapper its own node in its own place after the traversal ([7e5f1d8](https://github.com/nlemoine/wp-block-visitor/commit/7e5f1d837fbe9b7c98a532e42bc6173fe68d5b43))
* refuse a node returned from a hook when the tree already holds it elsewhere ([59e2e05](https://github.com/nlemoine/wp-block-visitor/commit/59e2e057ae684f11aaf85d5c2f014a7630b84f8a))
* refuse a parsed block array that has no blockName key ([f9b0ee9](https://github.com/nlemoine/wp-block-visitor/commit/f9b0ee95b17d0172b365f8a9747a55e81ba33cfa))
* refuse attributes that do not encode to a JSON object ([1bea24d](https://github.com/nlemoine/wp-block-visitor/commit/1bea24dea53c4c61372e01f9343097c7f55aca20))
* reject a root node as a child ([aa7df51](https://github.com/nlemoine/wp-block-visitor/commit/aa7df51f4d3ce77a88de9195dd808f6e33a90088))
* reject a serialized payload that lists a node in two places or inside itself ([1c758c3](https://github.com/nlemoine/wp-block-visitor/commit/1c758c3ac1b4060ba873cc13d3bab6cded6bfe31))
* reject an unlockChildren() call that has no lock to release ([60f3bf7](https://github.com/nlemoine/wp-block-visitor/commit/60f3bf7288bed86708b5f1964c8fcedf2bba4d27))
* reject any change to an ancestor's children from a visitor, appends included ([f222263](https://github.com/nlemoine/wp-block-visitor/commit/f222263993c509ab7b2b3912ecba592b98a85316))
* reject innerContent chunks that are neither strings nor placeholders ([dfa9b11](https://github.com/nlemoine/wp-block-visitor/commit/dfa9b11a88b23184398e3e6e472037d4b8eaf55a))
* report a node listed twice in a serialized payload as an invalid payload ([ae5baac](https://github.com/nlemoine/wp-block-visitor/commit/ae5baac40c457582e3395e92e781efe29538eca3))
* Run examples on tests WP instance ([4483764](https://github.com/nlemoine/wp-block-visitor/commit/448376400db6f5c2868504ed16f0eb7029654599))
* say a node has no inner blocks instead of giving the range 0 to -1 ([7ea4127](https://github.com/nlemoine/wp-block-visitor/commit/7ea4127005473e4b8b945868c3d5922f3e0b0020))
* say the block of a kept wrapper no longer has a parent ([0df5009](https://github.com/nlemoine/wp-block-visitor/commit/0df5009b87241869e625660b6140abf68f400b80))
* serialize list-shaped attributes as a JSON object instead of rejecting them ([417c0ef](https://github.com/nlemoine/wp-block-visitor/commit/417c0ef28d122713df2ca85d8696322a9a158bec))
* shift the insertion index by the own children removed before it, not after ([33a20d1](https://github.com/nlemoine/wp-block-visitor/commit/33a20d1b41f52020724775e868e5114701190509))
* split class names on any HTML whitespace and take an empty one as no class ([442323f](https://github.com/nlemoine/wp-block-visitor/commit/442323fbb338670104f0b777a6bf966ccc233c49))
* stop a traversal at the depth a parsed document is allowed to reach ([cd76418](https://github.com/nlemoine/wp-block-visitor/commit/cd76418f7396f47fcfd53604fb03cbea4f4187ed))
* stop BlockNode from duplicating, misplacing or dropping blocks ([a245432](https://github.com/nlemoine/wp-block-visitor/commit/a245432961577d5332acaaa677f04f534e28c6ee))
* take a list holding only the current node from leave() as no change ([beab775](https://github.com/nlemoine/wp-block-visitor/commit/beab775f78189c5b2c9605982e468ee119fd5f6a))
* take numeric attribute names as the integer keys PHP gives them ([cef68d5](https://github.com/nlemoine/wp-block-visitor/commit/cef68d576455ce6a3829d29914f8b5687e1d0b8f))


### Performance Improvements

* append and remove children at the end of a list without rebuilding it ([ab95934](https://github.com/nlemoine/wp-block-visitor/commit/ab9593464e13d301e6452cbe3e18409a8a2b5b1a))
* check node attachment by index and serialize straight from the nodes ([9326749](https://github.com/nlemoine/wp-block-visitor/commit/9326749f145c06b364bb899b162bd361e8b37138))
* encode block attributes once when serializing ([01a6d9d](https://github.com/nlemoine/wp-block-visitor/commit/01a6d9d584845866b43e73a2926dcadf6f1e23bd))
* inline the attachment check in the traversal loop ([1c7d253](https://github.com/nlemoine/wp-block-visitor/commit/1c7d253fc276f8df6687a21c82eeb40ffc72af4a))
* look at the last child first when searching for a child ([333033a](https://github.com/nlemoine/wp-block-visitor/commit/333033abc7d9794efdb6dc55fae4d6b10ae8a38f))
* skip the duplicate and former-parent checks for nodes the constructor builds ([dc3f337](https://github.com/nlemoine/wp-block-visitor/commit/dc3f3374f1113cdb1198964f998fbb1c55e6a1a8))
* take moved children out of their former parent in one pass ([85a946b](https://github.com/nlemoine/wp-block-visitor/commit/85a946b2bd1795aff1ea615fd37412febad2848c))


### Code Refactoring

* name the public parameters the way named arguments will read them ([1d2c910](https://github.com/nlemoine/wp-block-visitor/commit/1d2c9102f4d949b5ca9eac7b25d34b0e2fa4c9f8))
* rename clearContent() to clearInnerContent() ([be93054](https://github.com/nlemoine/wp-block-visitor/commit/be93054d0b351bc949e486da637c612332daceb3))
