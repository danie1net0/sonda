---
title: Como funciona
sidebar_position: 7
description: Sondas por offset de byte, um cache de cópias instrumentadas, um autoloader antes do do Composer, uma execução por worker.
---

O Sonda não reescreve nada que você veja: as cópias instrumentadas ficam num cache fora do projeto,
os arquivos originais mantêm os números de linha, e o relatório sai do php-code-coverage.

1. **Um autoloader antes do do Composer.** O bootstrap registra um autoloader antes do do Composer.
   Uma classe do diretório alvo é carregada com o código de uma cópia instrumentada, em cache por
   caminho, conteúdo e versão do instrumentador. O PHP lê esse código com o nome do
   arquivo original, então a reflexão e os stack traces mostram o arquivo do projeto. Os arquivos da chave `files` do Composer que estão dentro
   do alvo (helpers) são carregados das cópias instrumentadas no momento em que o Composer chega a
   eles, na ordem dele. O test runner carrega o autoload do Composer antes de chegar ao bootstrap,
   então um helper, ou uma classe que o runner carrega ao iniciar (a que um dataset do Pest usa,
   por exemplo), já estaria lá sem sondas: quando o bootstrap acha um, o processo começa de novo
   com um arquivo que o PHP roda antes de tudo (`auto_prepend_file`), e os workers do paralelo
   também começam com esse arquivo.
2. **Sondas por offset de byte.** A instrumentação lê o arquivo com o `nikic/php-parser` e insere
   as sondas por offset de byte no fonte original, sem reimprimir o código. Nenhuma linha muda de
   número, e `__FILE__` e `__DIR__` continuam apontando para o arquivo original. Uma sonda é uma
   atribuição num array (`Hits::$current[<id do arquivo>][<id da sonda>] = 1`); com o modo rápido,
   que é o padrão, uma referência local é ligada uma vez por função, e cada sonda vira uma única
   atribuição.
3. **A janela de cada teste.** Só as sondas executadas durante cada teste contam, como na janela
   que o PHPUnit dá ao Xdebug ou ao PCOV: código executado num data provider não conta como coberto.
   Como o PHPUnit, o Sonda também deixa de fora o que um teste executou quando o PHPUnit o marca como
   incompleto, o pula, o considera arriscado antes de parar de coletar (sem asserção, um erro antes de
   qualquer asserção, sem alvo de cobertura onde a configuração pede um, o limite de tempo), ou quando
   o teste não cobre nada (`#[CoversNothing]`, a não ser que o PHPUnit 13 receba
   `--disable-coverage-targeting`); esse teste guarda as sondas para o `--affected`, que precisa do
   que ele roda. O que um teste rodou num processo próprio também não conta quando o PHPUnit descarta
   o resultado desse processo: o processo escreveu na saída de erro, caiu ou deixou um resultado que
   o PHPUnit não consegue ler. Cada tentativa de um teste que o PHPUnit 13 repete conta por si, e um
   teste que roda outro teste dentro dele fica com o que os dois rodaram. Diferente do PHPUnit, o
   Sonda não restringe o que um teste cobre aos alvos de cobertura dele (`#[CoversClass]` e afins):
   veja as limitações conhecidas.
4. **Arquivos carregados pelo caminho.** O que o autoloader nunca vê vem instrumentado também: um
   arquivo PHP do diretório alvo que o código carrega pelo caminho, com `include` ou `require` (uma
   migration do Laravel, um arquivo de rotas, um teste que faz `require` do arquivo), abre a cópia
   instrumentada. Um stream wrapper de `file://`, registrado só nos processos que rodam testes, faz
   essa troca; toda outra operação de arquivo segue para o wrapper do próprio PHP. Ele só entra
   quando o diretório alvo tem arquivos que o autoloader não carrega (os que não declaram classe,
   interface, trait ou enum com nome, fora a chave `files` do Composer). `--includes` e
   `--no-includes` forçam a escolha. O processo de um teste isolado o tem até o teste começar, em
   todo caso: com `#[PreserveGlobalState(true)]`, o PHPUnit faz ali o `require`, pelo caminho, dos
   arquivos que o pai tinha incluído, as classes do alvo entre eles. Onde o wrapper não está nos
   testes, ele só entrega ali instrumentados os arquivos que o pai carregou assim, que o pai lista
   para ele: um teste isolado mede os mesmos arquivos que os outros.
5. **O que cada teste executou.** No fim de cada teste, o Sonda registra quais sondas ele executou,
   com o arquivo, o tamanho (`#[Small]`, `#[Medium]`, `#[Large]`), a duração, se falhou e se conta.
   Conjuntos iguais de sondas são guardados uma vez, porque os testes de uma suíte quase todos passam
   pelo mesmo código. É isso que o `--affected` e o `--covered-by` leem.
6. **Uma execução por processo, um relatório.** No fim de cada processo (cada worker do ParaTest
   incluído), a execução é gravada. O comando junta as execuções de todos os workers e monta o
   relatório com o php-code-coverage. Com `--covered-by`, cada linha e branch cobertos levam os nomes
   dos testes que os executaram, como no Xdebug: no HTML, passar o mouse numa linha mostra esses
   testes, e um teste que falhou aparece em vermelho.

## Custo

Uma sonda é uma atribuição num array, então o código instrumentado roda quase na velocidade do
original: na suíte Laravel da [comparação](comparison-with-xdebug.md), 174s com o Sonda contra 178s
sem cobertura, e 40s contra 42s com 10 workers do ParaTest. Pico de memória por worker, nos 10
workers de `tests/Feature/Filament` dessa suíte, com o wrapper de include ligado: 52 MB. Até a
1.14.2, esse wrapper prendia memória a cada operação de arquivo, e o pico chegava a 107 MB por worker.

## Onde as peças ficam

Cache e execuções ficam fora do projeto, num diretório privado do usuário (modo 0700): as cópias
instrumentadas rodam como código, então ninguém mais pode escrever ali. O Sonda recusa um diretório
de cache que pertença a outro usuário ou esteja aberto a outros. O diretório é o primeiro destes:

1. `$XDG_CACHE_HOME/sonda`, quando `XDG_CACHE_HOME` está definido (usado como está, nunca pulado:
   um que o Sonda não consegue usar o para, com o motivo);
2. `~/.cache/sonda`, quando `HOME` é um diretório que existe (o Sonda nunca cria o próprio `HOME`), o
   mais próximo de `~/.cache/sonda`, `~/.cache` e `HOME` que existe pertence ao usuário com que o
   Sonda roda, e `~/.cache/sonda` é, ou pode virar, um diretório privado desse usuário. De quem é
   esse diretório mais próximo, o Sonda lê pelo dono antes de criar qualquer coisa ali, nem mesmo o
   arquivo com que testa um diretório: num diretório de outro usuário, não cria nada. Assim o root
   com o `HOME` de outro usuário (`sudo -E`, ou um `sudo` que mantém o `HOME`) deixa essa home como
   estava, e um `~/.cache/sonda` existente onde o Sonda não grava, ou aberto a outros, é pulado em
   vez de dar erro;
3. `sonda-<uid>` no diretório temporário do sistema (`$TMPDIR`, em geral `/tmp`), em qualquer outro
   caso: sem `HOME`, com um `HOME` que não existe (`/nonexistent`), ou com um de outro usuário, como o
   `/` que o `docker run -u` dá.

Quando pula um `~/.cache/sonda` existente, o Sonda diz por quê numa linha que começa com `Warning:`
e nomeia o diretório em que trabalha no lugar. Se nada pode ser criado no diretório temporário
também, o Sonda para com os dois motivos, e só manda definir `XDG_CACHE_HOME` ou `HOME` quando não
havia `~/.cache/sonda` para pular e sabe com que usuário roda (abaixo).

O usuário com que o Sonda roda vem de `posix_geteuid()`, ou, onde o PHP não tem a extensão `posix`
(um pacote à parte no Fedora, no RHEL e no Alpine), de `/proc/self/status` (Linux): nenhum dos dois
cria nada. Só onde nenhum dos dois existe o Sonda o descobre por um arquivo que cria no diretório
temporário; se nada pode ser criado ali, ele não tem como saber se o `~/.cache/sonda` é seu, e para
só com esse motivo, mandando definir `XDG_CACHE_HOME`, ou `TMPDIR` com um diretório onde consiga
criar arquivos, com ou sem `HOME`: um `HOME` seu não ajudaria.

O mapa de testes do `--affected` fica ali também, a menos que `--map` o mova.
