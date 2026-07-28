SHELL := /bin/bash
VERSION ?= $(shell git describe --tags --abbrev=0 2>/dev/null | sed 's/^v//')
ZIP = poiskkino-dle-v$(VERSION).zip

.PHONY: release check-version deliver clean

release: check-version $(ZIP) update-v$(VERSION).json $(ZIP).hash

check-version:
	@test -n "$(VERSION)" || { echo "Нет git-тега vX.Y.Z — версия релиза берётся из тега"; exit 1; }

$(ZIP): check-version
	rm -f $@
	zip -r -q $@ Module -x 'Module/engine/poiskkino/log/*' 'Module/engine/poiskkino/data/config.php' 'Module/engine/poiskkino/data/update_state.json' 'Module/engine/poiskkino/data/cache_*.json'

update-v$(VERSION).json: $(ZIP)
	bash .ops/generate-manifest.sh $(ZIP)

$(ZIP).hash: $(ZIP)
	sha1sum $< > $@

deliver:
	@echo "Точка выкладки на poiskkino.dev не сконфигурирована (этап 5 feature-flow)"; exit 1

clean:
	rm -f poiskkino-dle-v*.zip poiskkino-dle-v*.zip.hash update-v*.json
