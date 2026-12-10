---
title: Referência da CLI
sidebar_position: 5
description: Todas as opções do sonda test e do sonda compare.
---

`sonda test` mede o projeto do diretório atual; `sonda compare` o mede com o Sonda e com o Xdebug e
compara os dois. `sonda --version` (ou `-V`) mostra a versão do sonda que está rodando; `sonda help`
imprime esta referência.

## `sonda test [opções] [argumentos do runner]`

Roda os testes do projeto do diretório atual com a instrumentação do Sonda e imprime a cobertura de
linhas e de branches do `<source>` do `phpunit.xml`. Nada é instalado no projeto.

### Escopo e veredito

| Opção | Significado |
|---|---|
| `--changed=<ref>` | mede só os arquivos do `<source>` alterados desde o merge-base com a referência (commitados, modificados e novos) e reprova se as linhas alteradas ou os métodos tocados tiverem algo descoberto. Veja [Só o que mudou](only-what-changed.md) |
| `--files=a,b` | mede só esses arquivos e reprova se sobrar algo descoberto neles, inteiros |
| `--affected` | com `--changed` ou `--files`, roda só os testes que executam o que mudou, pelo mapa que o Sonda mantém; sem mapa, ou com mudança que ele não explica (config, rotas, arquivo novo), roda a suíte inteira. Fica de lado, dizendo por quê, com piso de cobertura e quando o runner recebe os testes a rodar: caminhos, suítes, um arquivo de arquivos de teste, `--no-configuration`, `--all`, ou grupos no lugar dos de `<groups>`; e com grupos que escolhem os testes quando a configuração põe em grupos os de um diretório ou arquivo das suítes dela (`groups="..."`). Veja [Só os testes afetados](affected-tests.md) |
| `--map=<arquivo>` | onde guardar o mapa de testes do `--affected`, para o cache do CI |
| `--min-lines=<n>` | reprova se a cobertura de linhas do projeto inteiro ficar abaixo de n% (piso global, além dos 100% do que mudou). Com piso, o Sonda instrumenta e mede o `<source>` inteiro mesmo com `--changed` ou `--files`, cujo veredito continua olhando só os arquivos deles; o total impresso é o do projeto |
| `--min-branches=<n>` | o mesmo para branches |

### Relatórios

| Opção | Significado |
|---|---|
| `--html=<dir>` | grava o relatório HTML |
| `--clover=<arquivo>` | grava o relatório Clover |
| `--cov=<arquivo>` | grava o `.cov` do php-code-coverage, que serve a qualquer outro formato; no PHPUnit 12 e 13, um relatório refeito a partir dele não tem os branches de uma view do Blade (veja as [limitações conhecidas](../known-limits.md)) |
| `--cobertura=<arquivo>` | grava o relatório Cobertura, o formato que o GitLab lê para marcar a cobertura no diff do MR |
| `--code-quality=<arquivo>` | grava o que ficou descoberto como relatório de Code Quality do GitLab: cada trecho de linhas e cada branch sem teste vira um apontamento no diff do MR. Com `--changed` ou `--files`, só o que o veredito cobra; sem eles, o projeto inteiro. Os caminhos partem da raiz do repositório |
| `--text` | lista a cobertura de cada arquivo depois do total |
| `--covered-by` | cada linha e branch cobertos levam os nomes dos testes que os executaram, como no Xdebug; no HTML, aparecem ao passar o mouse na linha. Pesa numa suíte grande: com 5.615 testes, o HTML foi de 123 MB para 1,3 GB e a memória do relatório de 300 MB para 870 MB |

### O que é medido e como

| Opção | Significado |
|---|---|
| `--no-strict` | não exige o `else` de todo `if` nem o lado nulo de `?->`. Veja [Semântica dos branches](../branch-semantics.md) |
| `--no-fast` | sondas sem a referência local por função (uma atribuição por sonda é o padrão) |
| `--no-parallel` | não usa o ParaTest mesmo quando instalado |
| `--no-blade` | não mede as views do Blade (`resources/views`) de um projeto Laravel |
| `--views=a,b` | mede também as views do Blade dessas pastas. Veja [Views do Blade](../blade-views.md) |
| `--includes` | mede também os arquivos do diretório alvo carregados por `include` ou `require` direto (padrão: só quando o source tem arquivos sem classe, como migrations) |
| `--no-includes` | não mede esses arquivos |
| `-c <arquivo>` | o `phpunit.xml` a usar, também repassado ao runner. Uma pasta vale, como para o runner, pelo `phpunit.xml`, `phpunit.dist.xml` ou `phpunit.xml.dist` dentro dela |
| `--bootstrap <arquivo>` | o bootstrap do runner, à parte ou depois do `=`: o Sonda o tira do comando do runner, onde vai o bootstrap dele, e o roda depois do seu, no lugar do bootstrap do `phpunit.xml` |

### Argumentos do runner

As opções do Sonda levam o valor depois do `=` (`--changed=origin/master`, `--files=a.php`): à
parte, o valor iria para o runner, então o Sonda recusa. Qualquer outro argumento vai para o runner
(`php artisan test`, `pest`, `paratest` ou `phpunit`, o que o projeto tiver):
`sonda test --filter=Order`, `sonda test tests/Feature/Actions`, `sonda test --processes=3`.
Tudo depois do `--` também vai para o runner, mesmo o que parece opção do Sonda, menos o
`--bootstrap`, que continua cedendo ao do Sonda; depois de um segundo `--`, tudo vai intocado. O
PHPUnit aceita abreviação das suas opções (`--boot=x` por `--bootstrap=x`), que o Sonda não veria:
escreva `--bootstrap` e `--configuration` por extenso, ou o Sonda recusa a abreviação. Recusa
também a abreviação de uma opção cujo valor vem à parte (`--filt Order` por `--filter Order`), cujo
valor o Sonda tomaria por caminho de teste; com o valor junto (`--filt=Order`), ela passa, a menos
que abrevie uma opção cujo valor o próprio Sonda lê, `--testsuite`, `--exclude-testsuite`,
`--test-suffix`, `--test-files-file`, `--group` ou `--exclude-group` (`--testsu=Unit`), que o Sonda
recusa também com o valor junto, como recusa `--al` por `--all` e `--no-conf` por `--no-configuration`, que ele também lê. Vários caminhos (`sonda test tests/Unit tests/Feature/Actions`) rodam em
paralelo do mesmo jeito: o ParaTest só aceita um na linha de comando, então o Sonda os põe num
`phpunit.xml` gerado ao lado do do projeto (`.sonda-<8 dígitos hexadecimais>.phpunit.xml`), apagado
no fim. Ao lado do `--test-files-file`, cujos arquivos tomariam o lugar dessa suíte, os caminhos vão
ao runner como foram dados. Com `--no-configuration` dado ao runner e sem `-c`, o runner não lê
`phpunit.xml` nenhum, e a rodada também não: o Sonda não encadeia o bootstrap dele, e o
`phpunit.xml` que gera para vários caminhos só tem a suíte deles. Menos sob `php artisan test`: o
runner do Laravel passa o `phpunit.xml` do projeto ao PHPUnit e ao ParaTest mesmo assim, o que vence
o `--no-configuration`, então a rodada também o lê.

### Sinais

Ctrl-C, `kill` ou um job de CI cancelado encerra o `sonda test` como encerraria o runner sozinho,
com o código de saída que os shells dão a um comando que um sinal encerrou, 128 mais o sinal (130
no Ctrl-C, 143 no SIGTERM, 129 no SIGHUP), depois que o runner terminou e o Sonda apagou o que
gerou no projeto. O Sonda repassa o SIGTERM e o SIGHUP ao runner e espera por ele. O SIGINT ele não
repassa: o terminal manda o Ctrl-C ao runner também, e um segundo faria o PHPUnit parar sem o
tear-down do teste em que estava. Assim, um `kill -INT <pid>` mandado só ao Sonda deixa o runner
terminar a suíte, e então o Sonda sai como interrompido. Um sinal que o Sonda já recebe ignorado
continua ignorado, pelo runner também: sob `nohup`, fechar o terminal não interrompe a execução.
Isso pede as extensões `pcntl` e `posix` do PHP; sem elas, um sinal encerra o Sonda na hora: o
runner segue sozinho, e um `phpunit.xml` gerado para a execução fica no projeto até a próxima
execução do Sonda apagá-lo.

## `sonda compare <saída> [opções] [argumentos do runner]`

Mede o projeto com o Sonda e com o Xdebug (path coverage) e compara os dois, gravando `sonda.cov`,
`xdebug.cov`, `compare.txt` e `summary.txt` em `<saída>`. Precisa de um banco privado em
`DB_DATABASE` no ambiente e de uma máquina livre. Veja
[Comparação com o Xdebug](../comparison-with-xdebug.md) para o que ele faz e como ficam os resultados.

| Opção | Significado |
|---|---|
| `--processes=<n>` | workers do ParaTest, ou filas de lotes (padrão 3) |
| `--batch=<n>` | testes por lote do lado Xdebug, que numa suíte grande não termina de uma vez |
| `--xdebug=<so>` | o `xdebug.so` a carregar quando o PHP ainda não carrega o Xdebug (padrão: `xdebug.so` no `extension_dir` do PHP) |

Argumentos extras vão para o runner: `sonda compare output tests/Feature/Orders` mede só essa pasta.

## `sonda --version`

Imprime `sonda <versão>`: a versão que o Composer instalou (`sonda 1.16.0`) ou, num clone, a tag
mais próxima e os commits depois dela (`sonda 1.16.0-2-g8e8a744`).
