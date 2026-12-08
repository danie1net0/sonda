---
title: Começando
sidebar_position: 2
description: Requisitos, instalação pelo Composer ou por clone, e a primeira rodada.
---

O Sonda se instala como dependência de desenvolvimento, ou como um clone por máquina, e roda na raiz
do projeto que mede.

## Requisitos

- PHP 8.4 ou mais novo, com `git` no PATH para o `--changed`.
- No projeto medido: PHPUnit 11.5 (Pest 3), 12 (Pest 4) ou 13 (Pest 5), com o php-code-coverage
  da mesma versão, que trazem o `nikic/php-parser` que a instrumentação usa. O Sonda usa a fachada
  de eventos do PHPUnit, que é interna, e o CI roda a suíte nas três versões, na mais baixa e na
  mais recente de cada uma.

## Instalação

Como dependência de desenvolvimento do projeto, que é o jeito de travar a versão e deixar o Renovate
ou o Dependabot atualizá-la:

```bash
composer require --dev ddr/sonda
vendor/bin/sonda test
```

Sem instalar nada no projeto medido: um clone por máquina, uma vez, e o comando no PATH. O Sonda usa
então as dependências do próprio projeto (PHPUnit, php-code-coverage, php-parser):

```bash
git clone https://github.com/danie1net0/sonda.git /opt/sonda
ln -s /opt/sonda/bin/sonda /usr/local/bin/sonda
```

Atualizar é `git -C /opt/sonda pull`.

`sonda --version` (ou `-V`) mostra a versão do sonda que está rodando: a que o Composer instalou, ou
a tag do checkout.

```bash
$ vendor/bin/sonda --version
sonda 1.16.0
```

## Primeira rodada

Na raiz do projeto:

```bash
sonda test
```

O Sonda lê o `<source>` (`include` e `exclude`) e o `bootstrap` do `phpunit.xml`, roda os testes com
`php artisan test --parallel` (ou `vendor/bin/pest`, `vendor/bin/paratest`, `vendor/bin/phpunit`, o
que houver), e imprime:

```
Coverage: lines 11140/11232 (99.18%), branches 4303/4371 (98.44%)
```

Qualquer argumento que o Sonda não conhece vai para o runner: `sonda test --filter=Order`,
`sonda test tests/Feature/Actions`. Vários caminhos (`sonda test tests/Unit tests/Feature/Actions`)
rodam em paralelo do mesmo jeito: o ParaTest só aceita um na linha de comando, então o Sonda os põe
num `phpunit.xml` gerado ao lado do do projeto, apagado no fim.

Com `--changed` ou `--files`, a saída diz também o que o veredito olhou e o que ficou descoberto, e o
comando sai com erro quando sobra algo:

```
Coverage: lines 118/120 (98.33%), branches 61/63 (96.83%)
Of what changed: lines 40/42 (95.24%), branches 18/20 (90.00%)
Uncovered:
app/Actions/Scheduling/BookAppointmentAction.php: lines 57-58; branches 57-60
app/Models/ScheduleResource.php: branches 272
```

Quando não sobra nada:

```
Coverage: lines 121/121 (100.00%), branches 78/78 (100.00%)
Of what changed: lines 42/42 (100.00%), branches 20/20 (100.00%)
What changed is 100% covered.
```

`--text` lista a cobertura de cada arquivo depois do total, e `--html=<dir>` grava o relatório HTML
com cada linha e branch marcados. Todas as opções estão na [Referência da CLI](usage/cli-reference.md).

## Onde as coisas ficam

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
e nomeia o diretório em que trabalha no lugar, para onde vai também o mapa de testes do
`--affected` (a menos que `--map` o mova). Se nada pode ser criado no diretório temporário também,
o Sonda para com os dois motivos, e só manda definir `XDG_CACHE_HOME` ou `HOME` quando não havia
`~/.cache/sonda` para pular e sabe com que usuário roda (abaixo).

O usuário com que o Sonda roda vem de `posix_geteuid()`, ou, onde o PHP não tem a extensão `posix`
(um pacote à parte no Fedora, no RHEL e no Alpine), de `/proc/self/status` (Linux): nenhum dos dois
cria nada. Só onde nenhum dos dois existe o Sonda o descobre por um arquivo que cria no diretório
temporário; se nada pode ser criado ali, ele não tem como saber se o `~/.cache/sonda` é seu, e para
só com esse motivo, mandando definir `XDG_CACHE_HOME`, ou `TMPDIR` com um diretório onde consiga
criar arquivos, com ou sem `HOME`: um `HOME` seu não ajudaria.
