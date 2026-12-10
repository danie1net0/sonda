---
title: Só os testes afetados
sidebar_position: 4
description: Rode só os testes que executam o que mudou, pelo mapa de testes que o Sonda mantém.
---

`--affected` transforma o veredito do `--changed` ou do `--files` numa rodada de segundos: rodam só
os arquivos de teste que executam o código alterado.

## `--affected`

```bash
sonda test --changed=origin/master --affected
```

Cada rodada que instrumenta o `<source>` inteiro grava, fora do projeto, um mapa de quais arquivos
dele os testes de cada arquivo de teste executaram: uma rodada do projeto inteiro, e toda rodada com
`--affected`, que instrumenta o `<source>` inteiro mesmo para os poucos testes que roda e só relata o
que mudou. Uma rodada estreitada só por `--changed` ou `--files` instrumenta só os arquivos deles e
não ensina nada ao mapa: um teste visto pela primeira vez ali ficaria mapeado só a esses arquivos.

O mapa começa de uma rodada da suíte inteira que passa, sem argumentos para o runner além da
configuração (`-c`, `--configuration`), que o PHPUnit não parou antes do último teste e em que um teste de cada arquivo de teste das suítes terminou: das
suítes que o PHPUnit roda sem argumentos (as que o `defaultTestSuite` nomeia, ou todas), listados
pelo próprio iterador de arquivos do PHPUnit (um padrão como `tests/**` expandido como o PHPUnit o expande,
diretórios ocultos de fora), entre os arquivos que
declaram testes (uma classe abstrata ou um trait com nome de teste não tem testes seus: o PHPUnit
os roda sob as classes que o usam). Uma rodada com `--filter`, `--group`, caminhos de teste ou parada na primeira falha, ou uma que falhou,
que pode ter parado antes do fim, começaria um mapa que conhece só alguns dos testes, e um
`--affected` depois deixaria os outros de fora; e também uma rodada que passa e ainda assim roda só
alguns deles: uma que um ajuste `stopOn` do `phpunit.xml` para num teste arriscado, num aviso, numa
notice, numa depreciação, num teste pulado ou incompleto (`stopOnRisky`, `stopOnWarning`...), uma
que o `only()` do Pest estreita, uma que um teste encerra com `exit(0)` no PHPUnit 11. Uma rodada
dessas deixa sem mapa quem não tem mapa, e o `--affected` roda a suíte inteira até uma rodada da
suíte inteira passar. Uma rodada que passa e ainda assim deixa testes de fora diz isso depois dos
testes:

```
The test map does not start from this run: no test of tests/Unit/InvoiceTest.php finished, so the next --affected runs the whole suite.
```

Uma rodada que passa com argumentos para o runner também não começa mapa, já que eles podem
estreitá-la. Quando só eles impediram o mapa de começar (não estreitaram nada, como `--log-junit` ou
`--colors=never`), ela diz isso:

```
The test map does not start from this run: the runner got arguments (--log-junit=junit.xml), and a map starts only from a run of the whole suite with none but a configuration, so the next --affected runs the whole suite.
```

Havendo mapa, toda rodada que instrumenta o `<source>` inteiro acrescenta a ele, rode o que rodar.
Só uma rodada da suíte inteira que passa e roda todos os testes dela o prende à configuração como
ela está agora (veja `<configuration> changed since...` abaixo); uma que deixa testes de fora,
depois que a configuração mudou, diz isso:

```
This run does not hold the test map to phpunit.xml as it is now: no test of tests/Unit/InvoiceTest.php finished, so the next --affected runs the whole suite.
```

Cada configuração tem um mapa só seu: a suíte inteira do `phpunit.unit.xml` não é a do
`phpunit.xml`, e uma rodada de uma não sabe nada dos arquivos de teste que só a outra roda. Uma
rodada com `-c phpunit.unit.xml` começa ou acrescenta ao mapa dessa configuração e deixa o mapa da
configuração do próprio projeto como estava, e `sonda test -c phpunit.unit.xml --changed=...
--affected` escolhe os testes pelo mapa do `phpunit.unit.xml`, rodando a suíte inteira dele até uma
rodada dessa suíte inteira passar. A configuração é nomeada pelo caminho real, então `-c
./phpunit.xml` é a do próprio projeto.

Com `--affected`, junto do `--changed` ou do `--files`, o Sonda roda só os
arquivos de teste que executam o que mudou, mais os arquivos de teste que mudaram e todo arquivo de
teste que depende de um deles: que estende a classe dele ou o usa como trait, já que o PHPUnit roda
os testes herdados sob cada classe que os herda, ou que tira dados dele (`#[DataProviderExternal]`).
O mapa guarda, de cada arquivo de teste, os outros arquivos de teste da suíte inteira de que ele
depende. Os arquivos de teste que ele conhece, e os únicos entregues ao runner, são os que a suíte
inteira roda: das suítes que o PHPUnit roda sem argumentos, como o próprio iterador de arquivos do
PHPUnit os lista, seguindo links simbólicos e fora de diretórios ocultos, pelos caminhos reais pelos
quais o PHP nomeia as classes deles. Um arquivo de teste alterado que não declara teste que o runner
possa rodar (uma classe abstrata, um trait) nunca é entregue ao runner, que o recusaria: rodam no
lugar dele os arquivos de teste que dependem dele. Nem um que a suíte inteira não roda (num
diretório oculto, numa suíte que o `defaultTestSuite` deixa de fora, ou num diretório ou arquivo de
uma suíte cujo `phpVersion` o PHP que roda os testes não atende, que o PHPUnit pula), cuja falha a
suíte inteira nunca vê.

Um arquivo de teste cujas dependências o mapa não consegue ver roda qualquer que seja a mudança: um
com um teste de arquitetura, no grupo `arch`, onde o `arch()` do Pest põe cada um, ou onde o
`phpunit.xml` põe os testes de um diretório ou de um arquivo de uma suíte que o PHPUnit roda sem
argumentos (`<directory groups="arch">`, `<file groups="arch">`), que lê o código em vez de rodá-lo, e um com um teste que não atingiu sonda nenhuma, que não rodou código nenhum do
`<source>`: um teste que só usa reflection sobre classes, lê arquivos ou compara constantes e cases
de enum, ou um pulado antes de rodar qualquer código. O que um teste desses confere de uma classe as
sondas não veem, nem uma classe que outro teste carregou antes dele, e uma mudança dessa classe o
deixaria de fora. Os testes que cobrem o código alterado são todos esses, então o veredito é o
mesmo, em segundos em vez da suíte inteira. O comando diz o que está rodando:

```
Running only the affected tests: tests/Unit/Actions/PlaceOrderTest.php
```

Com muitos arquivos de teste, ele os conta: `Running only the affected tests: 11 of 12 test files`.

`--affected` precisa de `--changed` ou `--files`: são eles que dizem o que mudou. Sozinho, é
recusado com `The option --affected needs --changed or --files: they say what changed.`

## Quando a suíte inteira roda mesmo assim

O mapa não responde por tudo, e aí a suíte inteira roda, medindo o projeto todo para o mapa
aprender. O comando diz o motivo antes de rodar:

```
Running the whole suite and measuring the whole project: this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it.
```

Com argumentos para o runner (um `--filter`, um `--group`, um `--log-junit`), os testes rodam com
eles, e a linha começa com `Running the tests with the arguments for the runner and measuring the
whole project:`; uma rodada dessas não começa mapa.

Os motivos:

| Motivo impresso | Quando |
|---|---|
| `this project has no test map yet; a run of the whole suite that passes with no arguments for the runner creates it` | nenhuma rodada da suíte inteira da configuração passou ainda sem argumentos para o runner além da configuração e com todo arquivo de teste rodado (a primeira rodada, ou só rodadas com argumentos para o runner, caminhos de teste entre eles, que falharam, que o PHPUnit parou antes do último teste, ou em que nenhum teste de algum arquivo de teste terminou), o arquivo do mapa sumiu ou não pode ser lido, ou ele foi salvo por uma versão mais antiga do Sonda, cujo mapa esta não lê (as de antes do mapa de cada configuração entre elas) |
| `<configuration> changed since a run of its whole suite that passed last taught the test map` | a configuração não está mais como estava na última rodada da suíte inteira dela que passou sem argumentos para o runner além da configuração: uma que o git ignora (um `phpunit.xml` ao lado do `phpunit.xml.dist` que o projeto commita) não é mudança que o `--changed` lista, e ela pode rodar outros testes, ou rodá-los de outro jeito (uma variável do `<php>`, uma suíte, um grupo). Só uma rodada dessas, em que o PHPUnit foi até o último teste e um teste de cada arquivo de teste terminou, prende o mapa à configuração como ela está agora: uma rodada da suíte inteira que passa mas deixa um arquivo de teste de fora (todos os testes dele pulados por um requisito, o `only()` do Pest, uma parada da configuração) acrescenta o que rodou, não prende o mapa a nada e diz isso (`This run does not hold the test map to <configuration> as it is now: ...`), e o motivo fica até uma rodada dessas |
| `<path> ran outside the tests, in a setUpBeforeClass(), a data provider or the bootstrap` | código de um arquivo alterado do `<source>` rodou fora de qualquer teste: no `setUpBeforeClass()` ou num método `#[BeforeClass]`, num data provider, no bootstrap, depois do último teste ou num teste que nunca terminou. Ele não conta para nenhum teste, como na cobertura do PHPUnit, e qualquer teste pode depender dele |
| `no known test runs <path>` | mudou um arquivo do `<source>` que nenhum teste conhecido executa: um arquivo novo, ou um nunca executado |
| `<test>, which ran <path>, is gone` | um arquivo de teste que o mapa sabe que executa um arquivo alterado do `<source>` foi renomeado ou apagado desde então: com o nome novo, o mapa não sabe o que ele executa |
| `<test>, which ran <path>, is no longer a test file the whole suite runs` | um arquivo de teste que o mapa sabe que executa um arquivo alterado do `<source>` continua lá, mas a suíte inteira não o roda mais (o `phpunit.xml` mudou depois que o mapa o aprendeu): o runner não pode recebê-lo |
| `<path> changed and is neither a <source> file nor a test file the whole suite runs` | mudou qualquer arquivo fora do `<source>` e dos testes (configuração, rotas, migrations, `composer.lock`, um helper de teste), porque qualquer teste pode lê-lo, ou um arquivo de teste que a suíte inteira não roda (num diretório oculto, numa suíte que o `defaultTestSuite` deixa de fora, ou sob um `phpVersion` que o PHP que roda os testes não atende): os testes dele não contam, mas um teste da suíte inteira pode estendê-lo, o que o mapa não guarda |
| `no run that taught the test map ran <test>, a test file the whole suite runs` | um arquivo de teste que a suíte inteira roda, que declara testes e não mudou, é um que o mapa nunca viu rodar: commitado depois sem rodada que ensinasse o mapa (um `--affected` seguinte que o deixa de fora não ensina nada dele ao mapa), ou num diretório ou arquivo de uma suíte cujo `phpVersion` o PHP das rodadas que ensinaram o mapa não atendia, como numa matriz de versões do PHP no CI que divide um mapa só. Qualquer mudança pode afetar os testes dele |
| `<path> was deleted` | foi apagado um arquivo que não é teste, um do `<source>` entre eles, porque algum teste pode tê-lo lido, ou um arquivo de teste que o mapa não conhece, nem rodado nem como dependência |
| `<path> changed, declares no test the runner can run, and no known test file depends on it` | mudou um arquivo de teste que só tem uma classe abstrata, um trait, uma interface ou um enum, e o mapa não conhece arquivo de teste que o estenda, o use ou tire dados dele: uma classe base nova, por exemplo, que o mapa ainda não viu |

Oito outros casos deixam o `--affected` de lado sem consultar o mapa:

- Com piso de cobertura (`--min-lines`, `--min-branches`), a suíte inteira roda de qualquer jeito:
  `--affected ignored: with a coverage floor, the whole suite runs.`
- Com os testes a rodar já dados ao runner (`sonda test --changed=... --affected tests/Unit`):
  `--affected ignored: the tests to run were given.`
- Com as suítes a rodar dadas ao runner (`--testsuite`, `--exclude-testsuite`), que o PHPUnit
  ignoraria ao lado dos arquivos de teste que o `--affected` lhe passa, rodando testes da suíte
  inteira no lugar dos delas: `--affected ignored: the test suites to run were given.`
- Com um arquivo que lista os arquivos de teste a rodar dado ao PHPUnit 13 (`--test-files-file`),
  que os rodaria ao lado dos que o `--affected` lhe passa:
  `--affected ignored: the tests to run were given in a file (--test-files-file).`
- Com `--no-configuration` dado ao runner, que deixa de lado o `phpunit.xml`, cujas suítes,
  `<groups>` e grupos de diretórios e arquivos escolheram os testes que o mapa conhece, e rodaria,
  entre os arquivos de teste que o `--affected` lhe passa, testes que a rodada sem `--affected`
  deixa de fora:
  `--affected ignored: --no-configuration sets aside the configuration, by whose suites and groups the map learned the tests to run.`
- Com `--all` dado ao PHPUnit 12.5 ou mais novo, que deixa de lado os `<groups>` e o
  `defaultTestSuite` da configuração e assim roda testes que o mapa nunca viu:
  `--affected ignored: --all sets aside the groups and the default suite of the configuration, whose tests alone the map knows.`
- Com grupos dados ao runner (`--group`, `--exclude-group`) quando a configuração escolhe os seus
  (`<groups>`): o PHPUnit os põe no lugar dos da configuração, então, entre os arquivos de teste que
  o `--affected` lhe passa, rodaria testes que o mapa nunca viu e deixaria de fora os da mudança,
  aprovando uma rodada que falha sem o `--affected`:
  `--affected ignored: the groups to run were given, in place of those of the configuration, whose tests alone the map knows.`
  Sem `<groups>`, a rodada que ensinou o mapa rodou todos os grupos, e um grupo dado só estreita os
  testes afetados, como o `--filter` faz, a não ser que a configuração ponha testes em grupos (caso
  seguinte).
- Com grupos que escolhem os testes (`--group` ou `--exclude-group` dados ao runner, ou os
  `<groups>` da configuração) quando a configuração põe em grupos os testes de um diretório ou
  arquivo de uma suíte que o PHPUnit roda sem argumentos (`<directory groups="feature">`,
  `<file groups="smoke">`): o PHPUnit dá esses grupos só aos testes que acha nas suítes dele, não aos
  de um arquivo de teste dado pelo caminho, nem aos da configuração que o Sonda gera para o
  ParaTest, então, entre os arquivos de teste que o `--affected` lhe passa, rodaria testes que a
  rodada sem `--affected` deixa de fora e deixaria de fora testes que ela roda:
  `--affected ignored: groups choose the tests to run, and the configuration puts the tests of a directory or a file of its suites in groups (groups="..."), which the runner gives them only from its suites, not from the test files --affected would hand it.`

Um mapa desatualizado nunca deixa de fora um teste que roda o que mudou: ele começa de uma rodada da suíte
inteira, que rodou até o fim um teste de cada arquivo de teste que havia, e cada rodada que
instrumenta o `<source>` inteiro acrescenta o que os arquivos de teste que rodaram executam e os
arquivos de teste de que eles dependem, e só tira os arquivos de teste que a suíte inteira da configuração dela não roda mais, nunca o que um arquivo de teste executa, já que uma rodada com `--filter`,
`--group` ou parada na primeira falha roda só alguns testes de um arquivo. Um arquivo do `<source>` que o mapa
não conhece faz a suíte inteira rodar, e também um cujo código rodou fora dos testes, um de cujos
testes conhecidos algum foi renomeado ou apagado desde então, e um arquivo de teste da suíte inteira
que nenhuma rodada que ensinou o mapa rodou. O que ele pode fazer é rodar testes a mais. O que nenhuma rodada mostra é um
teste que depende de código que ele não roda: um que também roda código do `<source>` e, além disso,
usa só as constantes de uma classe que outro teste já carregou, inspeciona uma classe fora do grupo
`arch`, ou usa um valor que um teste anterior do processo dele deixou numa propriedade estática,
calculado por código que ele mesmo nunca roda. O `--affected` deixa esse teste de fora quando só
esse código muda, e passa onde a suíte inteira falha (veja as
[limitações conhecidas](../known-limits.md)).

## `--map=<arquivo>`

O mapa fica fora do projeto, no diretório de trabalho do Sonda. Ele nunca é refeito: uma rodada da
suíte inteira que passa o começa, cada rodada que instrumenta o `<source>` inteiro acrescenta a ele,
e uma rodada estreitada só por `--changed` ou `--files` o deixa como estava. Só um mapa que não pode
ser lido, ou um salvo por uma versão mais antiga do Sonda, num formato que esta não lê, conta como
nenhum, e a próxima rodada da suíte inteira que passa o monta de novo.
`--map=<arquivo>` o guarda em outro lugar, por exemplo dentro do projeto, para o cache do CI levá-lo
de um job ao outro. O arquivo guarda o mapa de cada configuração, com caminhos relativos ao projeto,
então serve a um checkout em outro diretório, e ele próprio não conta como mudança:

```yaml
coverage:
  cache:
    key: sonda-test-map
    paths: [.sonda/tests.map]
  script:
    - vendor/bin/sonda test --changed="$CI_MERGE_REQUEST_DIFF_BASE_SHA" --affected --map=.sonda/tests.map
```

Numa matriz de versões do PHP, dê a cada versão um cache próprio (`key: sonda-test-map-$PHP_VERSION`):
uma suíte cujos diretórios ou arquivos têm `phpVersion` roda outros arquivos de teste em cada versão,
e um job que acha no mapa só os arquivos de teste de outra versão, ou que não acha alguns dos seus,
roda a suíte inteira.

## `--covered-by`

```bash
sonda test --html=coverage/html --covered-by
```

Cada linha e branch cobertos levam os nomes dos testes que os executaram, como no Xdebug; no HTML,
aparecem ao passar o mouse na linha, e um teste que falhou aparece em vermelho. Pesa numa suíte
grande: com 5.615 testes, o HTML foi de 123 MB para 1,3 GB e a memória do relatório de 300 MB para
870 MB.

Tanto `--affected` quanto `--covered-by` dependem de o Sonda ler o arquivo e o tamanho de cada
teste. Quando ele não consegue para algum teste, a cobertura é a mesma, mas o comando avisa que esses
dois podem sair incompletos:

```
Warning: Sonda could not read the file or the size of some test; the coverage is the same, but --affected and --covered-by may come out incomplete: <problem>
```
