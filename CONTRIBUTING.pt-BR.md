# Como contribuir

[English](CONTRIBUTING.md)

## Rodar as verificações

```bash
composer install
vendor/bin/pest                      # a suíte
vendor/bin/pint --test               # estilo do código
vendor/bin/phpstan analyse           # análise estática
composer check                       # pint, phpstan, rector (dry-run), a suíte e o portão de mutação
```

O CI roda as mesmas verificações nos pull requests e na master, e falha pelo estilo do código como
pelo resto: rode `composer format` (Rector e Pint) antes do push. Algumas regras do `pint.json` são
arriscadas, as comparações estritas entre elas, e mudam o que o código faz: a correção delas passa
pelos testes e pelos portões como qualquer outra mudança.

Meça o código alterado com o Sonda em modo estrito. O script auxiliar cria uma cópia temporária do
instrumentador em outro namespace, para que até as classes de inicialização do Sonda possam ser
instrumentadas e os testes possam zerar o próprio estado das sondas sem apagar a medição. Os caches
dele, entre eles o mapa de testes que o `--affected` lê, ficam em `build/self-coverage` de uma
rodada para a outra:

```bash
composer test:coverage
# Ou escolha a base e os relatórios:
php tools/self-coverage.php --changed=origin/master --affected --html=build/coverage
```

A mutação usa o plugin de mutação do Pest, com PCOV e `opcache.enable_cli=0`. Sem PCOV, o portão
avisa e recorre ao Xdebug, que precisa ter `coverage` no `xdebug.mode`. O `composer test:mutation`
roda o `scripts/check-mutations.sh`, o portão do `composer check` e do CI: ele muta as linhas
cobertas dos arquivos de `src/` alterados desde o merge base com `origin/master`, e de todo arquivo
de `src/` que um teste alterado cobre (os testes alterados rodam uma vez com PCOV para achá-los), e
falha quando um mutante sobrevive. Um teste apagado, ou uma mudança no resto de `tests/`
(`tests/Support`, `tests/Pest.php`, `tests/Fixtures`), pode enfraquecer qualquer teste, e muta o
`src/` inteiro. `MUTATION_BASE` escolhe outra base; `MUTATION_SCOPE=all` muta o `src/` inteiro. As
classes de compatibilidade das versões do php-code-coverage que o PHPUnit instalado não instala
(`tools/files-left-out-by-phpunit-version.php`) ficam fora do `<source>` dele e não recebem mutante:
o portão recusa uma que tenha mudado e diz qual PHPUnit a mede. Instale essa versão para mutá-la,
como faz o CI, com um job de mutação por versão do PHPUnit que deixa as classes das outras versões
para os jobs delas (`MUTATION_OTHER_VERSIONS=skip`), dividido em quatro partes dos arquivos
(`MUTATION_SHARD=1/4` a `4/4`, `tools/mutation-shard.php`). O portão roda o Pest pelo
`tools/mutation-pest.php`: o plugin filtra os testes de um mutante pelo nome, e para uma linha que
uns 250 testes cobrem, o PCRE recusa o filtro, nenhum teste roda e o mutante conta como morto. Para
mutar as classes de uma versão:

```bash
composer require --no-update "phpunit/phpunit:^11.5" && composer update -W
php tools/phpunit-for-installed-coverage.php
composer test:mutation
git checkout composer.json && composer update -W && php tools/phpunit-for-installed-coverage.php
```

Para uma classe só, enquanto você trabalha nela:

```bash
XDEBUG_MODE=off tools/mutation-pest.php tests/Unit/ProbeTest.php --mutate --parallel --class='Sonda\Probe'
```

## O que uma mudança precisa ter

- Testes da mudança, no arquivo de teste da classe (um arquivo de teste por classe, espelhando o
  `src/`), com as descrições em inglês.
- 100% das linhas e 100% dos branches do código que você acrescentou ou alterou, medidos com o
  comando acima. Código que parece inalcançável é removido, não excluído da cobertura.
- Nenhum mutante sobrevivente no que você mudou (`composer test:mutation`). Um mutante equivalente é
  removido reescrevendo o código, não excluído.
- Os pontos de entrada (`autoload.php`, `bootstrap.php`, `prepend.php`, `report.php` e `bin/sonda`)
  ficam fora dos dois portões: o `<source>` do `phpunit.xml.dist` e o portão de mutação só têm o
  `src/`. Os testes os rodam em processos próprios (`tests/Feature/EntryPointsTest.php`,
  `tests/Feature/SondaCommandTest.php`), como script principal ou como `auto_prepend_file`, que o
  Sonda não consegue instrumentar e o plugin de mutação não vê. Mantenha-os finos: a lógica vai para
  uma classe de `src/`, e uma mudança num ponto de entrada precisa de um teste nesses arquivos que
  falhe sem ela.
- Pint, PHPStan e Rector limpos. Eles conferem `src/`, os pontos de entrada e `tools/`; o Rector
  confere também os testes. O PHPStan deixa de fora `tools/compare.php` e `tools/inspect.php`, os
  diagnósticos de uma comparação com o Xdebug: eles leem os relatórios de qualquer versão do
  php-code-coverage como dados sem tipo, e nenhum portão os roda.
- Chaves no corpo de toda estrutura de controle; nada de `else`, `elseif` nem `if` aninhado. Use
  guard clauses e separe as etapas lógicas com linhas em branco. Monte por atribuição os arrays
  devolvidos. O `CodingStandardsTest` confere o código executável, os testes e as ferramentas em
  PHP; as strings das fixtures exercitam de propósito toda sintaxe do PHP que o instrumentador
  aceita.
- Mensagens de commit no formato [Conventional Commits](https://www.conventionalcommits.org/)
  (`fix:`, `feat:`, `perf:`, `docs:`...). O semantic-release decide a próxima versão por elas: um
  `fix` é um patch, um `feat` é uma minor, um rodapé `BREAKING CHANGE` é uma major.
- A documentação do projeto existe em inglês e em português (os READMEs, este guia e `website/`):
  atualize as duas versões na mesma mudança.

## Relatar um bug

Abra uma issue com:

- a saída de `sonda --version`;
- a versão do PHP, o executor dos testes (PHPUnit, Pest, ParaTest, `artisan test`) e a versão dele;
- o comando exato que você rodou e o que ele imprimiu;
- quando o erro é da própria instrumentação (um arquivo que não carrega, uma linha contada errado),
  um arquivo PHP mínimo que o reproduza. O `php tools/lint-corpus.php <pasta> 1` instrumenta uma
  pasta inteira e confere se o PHP continua válido, que é o jeito mais rápido de achar esse arquivo.
