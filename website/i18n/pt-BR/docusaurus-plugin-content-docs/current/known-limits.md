---
title: Limitações conhecidas
sidebar_position: 13
description: O que o Sonda não faz, ou faz diferente do Xdebug.
---

As limitações achadas até agora; uma issue é bem-vinda para qualquer outra.

- **Views do Blade**: só as pastas `resources/views` do projeto são achadas sozinhas; outra pasta
  entra com `--views`.
- **Views do Blade com `view.cache` desligado.** Com `'cache' => false` no `config/view.php`, o
  Laravel compila cada view de novo a cada renderização, por cima da cópia instrumentada, e as views
  rodam sem sondas. O Sonda as deixa fora do relatório e avisa no stderr:

  ```
  Sonda: Laravel compiles the views again at every render (view.cache is false): views not measured.
  ```

- **Os branches de uma view num `.cov` no PHPUnit 12 e 13.** O `.cov` (`--cov`, `report.php`)
  guarda só os dados de uma view, no caminho do template. Um relatório que o php-code-coverage 12
  ou 14 refaz a partir dele (o phpcov, por exemplo) analisa o template como PHP, não acha a função
  `view` e deixa de fora os branches da view; as linhas estão lá. Os branches de uma view aparecem
  nos relatórios que o Sonda grava (`--html`, `--clover`, `--cobertura`, `--code-quality` e o
  resumo). No PHPUnit 11.5 o `.cov` os mantém.
- **Arquivo da chave `files` do Composer carregado duas vezes.** Um arquivo da chave `files` do
  Composer que outro arquivo do diretório alvo também carrega por `require` direto seria declarado
  duas vezes, da cópia instrumentada e do próprio caminho. O comando se recusa a rodar nesse caso,
  resolvendo `__DIR__`, `__FILE__` e `dirname()` no argumento do `require`:

  ```
  app/helpers.php is in Composer's files key and is still loaded by a direct require in app/Boot.php:3: under Sonda it would be declared twice. Drop the require.
  ```

- **Um `catch` que uma exceção atravessou.** A linha de um `catch` que uma exceção de outro tipo
  atravessou aparece como descoberta (o Xdebug a conta como executada).
- **Uma linha em que a expressão continua depois de um `match`.** A Sonda conta como executada,
  assim que o `match` dá o seu valor, uma linha em que começa uma parte da expressão em volta dele,
  depois do `match` ou na linha em que ele termina: essa linha aparece coberta mesmo quando um
  operando entre o `match` e essa parte lança antes, e descoberta quando um `?->` antes do `match`
  o pula e a expressão continua. Uma linha só de parênteses ou colchetes que fecham não tem código:
  o PHP não compila nada ali, então a Sonda, como o PCOV, nunca a conta como executada (o
  php-code-coverage ainda pode listá-la, como descoberta). A linha em que termina uma closure
  aninhada na expressão, ou a linha do token que vem depois de uma arrow function aninhada, guarda o
  código que o PHP compila depois dessa função: ela conta quando a expressão inteira dá o seu valor,
  menos onde a expressão precisa continuar uma variável ou uma referência (o array de um `foreach`
  por referência, um `unset()`, o que uma função devolve por referência) ou não devolve valor
  (`throw`, `exit`, `yield`): ali ela também conta junto com o `match`.
- **Outro stream wrapper para arquivos.** O PHP lê o código instrumentado com o nome do arquivo
  original, então a reflexão e os stack traces mostram o arquivo do projeto. Onde outro stream
  wrapper responde por `file://` (o do `dg/bypass-finals`, por exemplo), a cópia instrumentada é
  incluída pelo próprio caminho: o `ReflectionClass::getFileName()` e os stack traces mostram a
  cópia no cache. O Sonda deixa esse wrapper no lugar dele, então um arquivo do alvo que o código
  inclui pelo caminho fica sem medição, como fica uma classe do alvo que o processo de um teste
  isolado com `#[PreserveGlobalState(true)]` carrega pelo caminho antes do teste; quando o wrapper
  já está lá antes do bootstrap, o Sonda avisa.
- **Verificação de acesso sob o stream wrapper.** Enquanto o wrapper do Sonda responde por
  `file://` (nos processos dos testes, quando o alvo tem arquivos que o código inclui pelo
  caminho), o PHP responde `is_writable()`, `is_readable()` e `is_executable()` pelos bits de
  permissão do arquivo e pelo usuário e grupos do processo, como faz com qualquer stream wrapper
  escrito em PHP, e não pelo sistema: onde uma ACL, ou o root, pode escrever o que os bits proíbem,
  a resposta difere da que se tem sem o Sonda. Abrir o arquivo continua com a resposta do sistema.
  E uma abertura que falha ali dá o aviso que o PHP dá sem o Sonda, um só e com o nome da mesma
  função, mas com a chamada do wrapper que falhou no lugar do motivo do sistema:
  `file_get_contents(/ausente): Failed to open stream: "Sonda\IncludeWrapper::stream_open" call
  failed` onde o PHP diz `No such file or directory`, e `dir_opendir` para um diretório
  (`opendir()`, `scandir()`). O `error_get_last()` e a exceção do `new SplFileObject()` ou do
  `new DirectoryIterator()` trazem essa mensagem também. O include de um arquivo que não existe dá
  os dois avisos do PHP, o primeiro com essa chamada no lugar do motivo. Um arquivo aberto ali mantém o buffer de leitura, que
  o PHP nunca tira de um stream wrapper escrito em PHP: o `stream_set_read_buffer($arquivo, 0)` dá
  -1, e o arquivo segue com buffer. O `--no-includes` deixa o wrapper fora dos testes, como um
  alvo cujos arquivos o autoloader carrega, mas o processo de um teste isolado o tem até o teste
  começar. Ali ele só entrega instrumentados os arquivos que o pai carregou assim: o arquivo do
  teste, que aquele processo carrega pelo caminho, e um arquivo que um bootstrap carrega não são
  medidos em nenhum dos dois.
- **OPcache nos processos dos testes.** O OPcache guarda o código compilado pelo caminho do
  arquivo, e o código instrumentado é lido com o caminho do original: um tomaria o lugar do outro,
  na execução e nos processos seguintes que dividem o cache em arquivo dela. O Sonda desliga o
  OPcache nos processos que rodam os testes, do bootstrap em diante, e a suíte fica sem o que o
  OPcache pouparia ali.
- **`get_defined_vars()` chamado por outro nome.** No modo rápido (o padrão), cada função tem uma
  referência local chamada `$__sonda`. A chamada direta a `get_defined_vars()` não a vê; a que
  chega a ela por outro caminho (`compact('__sonda')`, variável variável) vê.
- **Variável que uma arrow function por referência não acha.** O `fn&(...) => expr` vira a
  closure que abrevia, que recebe as variáveis da expressão por `use` (veja a semântica de
  branches), e um `@` cala o aviso que o `use` dá de uma variável que o escopo não tem, que a arrow
  function deixaria de fora. Dentro da closure essa variável vale null: lê-la não dá o aviso
  `Undefined variable` quando a closure é chamada, e o `get_defined_vars()` e o `compact()` da
  expressão a listam. Nenhuma reescrita mantém a referência devolvida e deixa a variável de fora.
- **Ticks.** Com `declare(ticks=1)`, o PHP chama as funções de tick depois de cada instrução que
  roda, e as sondas que o Sonda escreve no código também são instruções: num arquivo instrumentado
  uma função de tick roda mais vezes do que sem o Sonda (7 vezes em vez de 3 num script curto).
  Código cujo resultado depende de quantos ticks há, como um contador de ticks, dá outro resultado
  sob o Sonda.
- **Um case que o PHP dobra pelo que só a execução sabe.** O PHP calcula, ao compilar, uma
  condição de `case` ou de match feita de constantes e a compara na linha do `switch` ou do
  `match`: a linha do case fica sem código. O Sonda lê o arquivo sozinho e dobra o mesmo, mas não
  tem como saber o que está definido antes de o PHP compilar o arquivo: uma constante do usuário
  (`define()`, `const`), uma constante de uma classe de outro arquivo já carregada, ou de uma
  classe do arquivo que estende uma classe do PHP ou de outro arquivo. Também não dobra uma
  constante que uma classe cita pelo próprio nome no lugar de `self::`. O Sonda conta essa condição,
  e cada uma depois dela, na própria linha, coberta quando o switch chega nela, onde o Xdebug não
  acha código. Aparece mais nas views, que compilam com a aplicação já de pé: `@case(MINHA_CONSTANTE)`.
  No sentido contrário, o PHP liga uma classe só ao rodar quando um método dela troca um tipo do pai
  por uma classe declarada mais abaixo no arquivo (`function find(): Order` sobre
  `function find(): Model`): as condições que citam as constantes dela são comparadas na própria
  linha, e o Sonda, que toma a classe por ligada, as mostra descobertas.
- **Uma arrow function passada a um método estático de uma classe de outro arquivo.** Quando uma
  arrow function passada a uma chamada termina numa linha só dela, o PHP a envia nessa linha, e se
  essa linha conta depende do que o PHP sabe ao compilar a chamada: um método que ele conhece recebe
  a função por um opcode que o PCOV pula, qualquer outro por um que ele conta. O Sonda lê o arquivo
  sozinho: conhece os métodos estáticos públicos das classes do próprio PHP, de uma classe declarada
  acima, no topo do arquivo, que o PHP liga ao compilá-lo (sem interface, sem trait, com um pai que
  ele conhece), e os métodos declarados acima na classe em que a chamada está. Uma classe de outro
  arquivo que a execução já carregou quando o PHP compila o arquivo é conhecida do PHP e não do
  Sonda, que conta aquela linha onde o PCOV não acha nada a contar (`Helper::each($items, fn ($item) =>`
  com `Helper` em outro arquivo). O mesmo vale para uma função do usuário de outro arquivo. E, num
  namespace, uma função do PHP que o PHP chama sem frame (`in_array`, `implode`...) pelo nome não
  qualificado roda como a função do namespace quando o namespace declara uma com esse nome: o Sonda
  toma a chamada pela do PHP.
- **A linha de um aviso na condição que encerra uma sequência de cases dobrados.** O PHP dobra as
  condições de um `switch` ou de um `match` a partir da primeira enquanto procura uma tabela de
  saltos e, da primeira que não consegue dobrar inteira, as partes que consegue (uma constante, a
  leitura de um array literal). Essas partes viram valores na linha em que o assunto termina, e o
  código que as usa, a leitura de um elemento, `%`, uma concatenação, dá o aviso ou a exceção
  nessa linha. Na cópia instrumentada, a sonda de um case literal antes dessa condição encerra a
  sequência: o PHP compila a condição como está escrita, e o aviso, `Undefined array key` de
  `$lista[PHP_EOL]` ou o `DivisionByZeroError` de `$valor % ZERO`, por exemplo, cita a linha da
  condição. O erro de um `match` que nenhum braço aceita (`UnhandledMatchError::getLine()`) e o
  aviso de um assunto indefinido mudam do mesmo jeito, da linha do `match` para a linha do seu
  último braço. A cobertura é a mesma; só muda a linha que a mensagem dá.
- **A linha de um aviso do código logo depois de um ternário, de um `??` ou de um match.** O PHP dá
  ao código que compila depois de uma expressão, a comparação de um `case`, um `echo`, a linha da
  última parte da expressão que compilou. O Sonda sonda um ternário, um `??` ou um match logo
  depois de ele dar o valor, e o código depois dele fica com a linha em que a expressão termina.
  As duas diferem quando essa última parte termina antes: o argumento de uma chamada numa linha só
  dele, acima da linha que fecha o parêntese, ou o último braço de um match, acima do seu `}`. Um
  aviso desse código, `Object of class stdClass could not be converted to int` ou
  `Array to string conversion`, por exemplo, cita então a linha seguinte. A cobertura é a mesma; só
  muda a linha que a mensagem dá.
- **Um php-parser mais antigo que o PHP.** O Sonda lê o código com o php-parser, que aprende a
  sintaxe de cada PHP depois dele (o operador pipe `|>` do PHP 8.5 pede o php-parser 5.5). Um
  arquivo do alvo que o PHP roda e o php-parser não lê roda sem sondas: o comando avisa que ele
  fica sem medição, com o erro do parser. Atualizar o `nikic/php-parser` resolve.
- **Carregado antes da instrumentação, num processo que não pode recomeçar.** Um arquivo do alvo
  que já está carregado quando o bootstrap roda faz o processo começar de novo (veja como
  funciona). Um teste que o PHPUnit roda em processo separado, e um worker do paralelo iniciado sem
  o `PhpExecutableFinder` do Symfony, não podem: o Sonda diz quais arquivos ficam sem medição
  naquele processo. O PHPUnit 11 inicia o processo de um teste isolado sem o arquivo de prepend,
  então um helper da chave `files` do Composer fica sem medição ali. O PHPUnit toma qualquer coisa
  que esse processo escreva na saída de erro por um erro do teste, então o Sonda não escreve nada
  ali: o comando dá o aviso depois da suíte.
- **Extensões da linha de comando, num processo que recomeça.** O processo que começa de novo
  mantém as configurações dadas ao PHP (`-d`, o arquivo do `-c`, `-n`), mas não uma extensão
  carregada com `-d extension=` ou `-d zend_extension=`, nem um valor com `${`, que o leitor de ini
  lê como variável de ambiente da segunda vez: uma configuração assim vai no php.ini.
- **Linhas de fechamento no PHPUnit 13.** O php-code-coverage 14 conta como executáveis algumas
  linhas de fechamento em que o Sonda não põe sonda, como o `})($valor);` de uma closure chamada
  onde é escrita. Essa linha aparece como descoberta mesmo quando rodou; é raro, um punhado de
  linhas em centenas de arquivos. O PHPUnit 11 e o 12 não a contam.
- **Código morto no PHPUnit 13.** O php-code-coverage 14 marca o código morto como não executável
  (depois de um `return`, `throw` ou `exit`, o corpo de um `if (false)`), mas um branch dentro dele
  ainda conta, nunca coberto: o arquivo fica abaixo de 100% dos branches sem linha descoberta que o
  mostre. Com o Xdebug ele faz o mesmo para os branches que o PHP compila, como o corpo de um
  `if (false)`; o Sonda conta também os branches de uma decisão depois de um `return`, que o Xdebug
  não vê. No PHPUnit 11 e no 12, o Sonda não dá linha, como o PCOV, ao código depois de um `return`,
  `throw`, `break`, `continue` ou `goto` que nenhum rótulo para onde um `goto` salta alcança; o
  resto do código morto aparece descoberto: o corpo de um `if (false)` e o código que só um `goto`
  decide. O Sonda toma um rótulo por alcançado quando algum `goto` da função salta para ele, mesmo
  um que o PHP não alcança (um `goto` de volta a um rótulo depois de um `return`), e não segue o
  `goto` que salta para dentro de um `if`: a linha desse `if`, que o PCOV conta como executada, e o
  `else` dele, que o PHP nunca alcança, aparecem descobertos. Nos dois casos, a saída é remover o
  código morto.
- **Alvos de cobertura.** O PHPUnit conta para um teste com alvos de cobertura (`#[CoversClass]`,
  `#[CoversMethod]`, `#[CoversFunction]`, `#[CoversTrait]`, ou `@covers` no PHPUnit 11) só as linhas
  dos alvos; o Sonda conta toda linha que o teste rodou, como o PHPUnit faz para um teste sem alvos.
  O PHPUnit 12 e o 13 entregam ao php-code-coverage os próprios alvos, que só a análise dele dos
  arquivos-fonte transforma em linhas, enquanto o Sonda registra as sondas de cada teste enquanto
  ele roda. No PHPUnit 11, um teste cujo método tem `@covers` numa classe com `@coversNothing` conta
  para o PHPUnit e fica de fora no Sonda, que lê `#[CoversNothing]` e `@coversNothing` na classe ou
  no método do mesmo jeito. Onde a configuração é estrita com os metadados de cobertura
  (`beStrictAboutCoverageMetadata`), o PHPUnit não conta nada para um teste que rodou código fora
  dos seus alvos e do código que eles usam, e o considera arriscado; com o Sonda, o PHPUnit não
  coleta cobertura própria e não confere nada disso, então o teste não fica arriscado e o Sonda
  conta toda linha que ele rodou.
- **Um erro depois de `expectNotToPerformAssertions()`.** Um teste que dá erro antes de qualquer
  asserção não conta nem para o PHPUnit nem para o Sonda, a não ser que não se espere que ele faça
  asserções. O Sonda sabe disso só pelo `#[DoesNotPerformAssertions]`: um teste que chama
  `$this->expectNotToPerformAssertions()` e depois dá erro mantém a cobertura no PHPUnit, e o Sonda
  a deixa de fora.
- **Um teste cujo `setUp()` dá erro.** O PHPUnit não finaliza um teste cujo `setUp()`, ou o que roda
  antes dele, deu erro, mas conta o que o teste rodou, como para qualquer teste que deu erro. O
  Sonda encerra o teste quando ele dá erro, com as asserções que ele fez até ali: o que o
  `tearDown()` dele roda depois disso conta para o PHPUnit e não para o Sonda, assim como o que o
  `tearDownAfterClass()` roda num teste em processo separado cujo `setUpBeforeClass()` deu erro
  ali. Um throwable de um tipo que o teste registrou como falha (`registerFailureType()`) lançado
  no `setUp()` encerra o teste sem nenhum evento que diga isso ao Sonda: o PHPUnit conta o que o
  teste rodou, o Sonda não.
- **Testes repetidos no PHPUnit 13 antes do 13.4.2.** Antes do 13.4.2, o PHPUnit segura os eventos
  de cada tentativa de um teste repetido (`#[Retry]`, `--retry`) e manda só os da última tentativa,
  depois que todas rodaram. O Sonda então conta o que todas as tentativas executaram na última, e não
  mede as views do Blade que um teste repetido renderiza quando ele é o primeiro teste do processo a
  subir a aplicação. A partir do 13.4.2 cada tentativa conta por si, como na cobertura do próprio
  PHPUnit, e as views são medidas.
- **Um teste que roda outro teste.** Um teste que roda outro teste dentro dele (`$test->run()`, como
  os testes do próprio PHPUnit fazem) fica com tudo o que os dois rodaram, antes e depois do teste de
  dentro, e passa ou falha pelo próprio resultado. A cobertura do próprio PHPUnit credita ao teste de
  fora só o que rodou até o fim do de dentro, e o marca como falho.
- **Um teste que usa só as constantes de uma classe já carregada, no `--affected`.** O arquivo de
  uma classe carrega uma vez por processo, e um teste que só lê as constantes dela ou os cases do
  enum não roda nada do código dela: o Sonda vê esse uso só no teste que carrega o arquivo. O mapa
  guarda esse teste à parte, e uma mudança do arquivo o roda quando algum teste, daquela rodada ou
  de uma posterior, também roda o código do arquivo; enquanto nenhum teste o roda, uma mudança nele
  roda a suíte inteira. Um teste posterior do mesmo processo que também usa só as constantes, depois
  que outro teste carregou o arquivo, continua invisível quando roda também outro código do
  `<source>`, e o `--affected` o deixa de fora quando o arquivo muda (um que não roda código nenhum
  roda sempre, como diz o próximo item). O mesmo vale para um teste que usa só as constantes de uma classe carregada fora de
  qualquer teste (no `setUpBeforeClass()`, num data provider, no bootstrap): um arquivo cujo código
  roda ali faz a suíte inteira rodar quando muda, mas um só carregado ali não, já que o `covers()`
  do Pest carrega toda classe que nomeia quando o arquivo de teste carrega, e uma mudança em cada uma
  rodaria a suíte inteira.
- **Estado que um teste deixa numa propriedade estática, no `--affected`.** Os testes de um processo
  compartilham as propriedades estáticas das classes que usam: um valor que um teste anterior
  calculou e guardou ali (um resultado memoizado, um singleton, um registro) um teste posterior lê
  sem rodar o código que o calculou, e o Sonda vê esse código só no teste anterior. Quando só esse
  código muda, o `--affected` roda o teste anterior e deixa o posterior de fora, e passa onde a suíte
  inteira, ou o teste posterior sozinho, falha. Nenhuma rodada consegue mostrar uma dependência
  assim. O `backupStaticProperties` do PHPUnit (`#[BackupStaticProperties(true)]` na classe de
  teste, ou `backupStaticProperties="true"` no `phpunit.xml`) devolve as propriedades estáticas
  depois de cada teste, então cada teste calcula o que usa e o mapa vê isso. Algumas ele deixa como estão, porém: a que,
  quando o teste começa, não está inicializada (um `private static int $rate;` tipado sem padrão) ou
  guarda um valor que o PHPUnit não consegue serializar (uma closure, uma classe anônima, um recurso,
  ou um array ou objeto que guarde um deles, como um container com bindings em closure), e, de uma
  classe carregada pela primeira vez durante o teste, aquela cujo padrão é `null` ou que não tem padrão
  (um `private static ?int $rate = null` mantém o valor). Reiniciar o estado no `tearDown()` serve
  para qualquer uma.
- **Um teste que inspeciona o código em vez de rodá-lo, no `--affected`.** Um teste de arquitetura
  lê as classes com um parser ou por reflection, e uma classe que outro teste carregou antes dele não
  carrega de novo: as sondas não veem nada do que ele confere. O `--affected` roda, qualquer que seja
  a mudança, todo arquivo de teste com um teste no grupo `arch`, onde o `arch()` do Pest põe cada um
  (Pest 3, 4 e 5), todo arquivo de teste que o `phpunit.xml` põe nele (`<directory groups="arch">`,
  `<file groups="arch">`), e todo arquivo de teste com um teste que não atingiu sonda nenhuma do `<source>`:
  um teste que só usa reflection sobre classes, lê arquivos ou compara constantes, e também um pulado
  ou marcado como incompleto antes de rodar qualquer código, o `todo()` do Pest entre eles. O que ele
  não vê é um teste fora do grupo `arch` que inspeciona uma classe e também roda código do
  `<source>`: um teste de reflection num teste de feature do Laravel, cujo `setUp()` sobe a
  aplicação, ou um teste de arquitetura assim de outra ferramenta (PHPat, PHPArkitect). O
  `--affected` o roda só quando o que ele rodou muda; ponha-o no grupo `arch` (`#[Group('arch')]`,
  `->group('arch')`, `groups="arch"` no diretório ou no arquivo dele no `phpunit.xml`) para o
  `--affected` rodá-lo sempre.
- **Um arquivo de teste em que nenhum teste termina, no `--affected`.** O mapa de testes só começa
  de uma rodada em que um teste de cada arquivo de teste das suítes que o PHPUnit roda sem
  argumentos terminou, entre os arquivos que declaram testes. Um arquivo de teste em que nenhum teste
  termina numa rodada da suíte inteira (todos num grupo que a configuração exclui, todos pulados por
  um requisito antes de começar) impede o mapa de começar, e o `--affected` roda a suíte inteira
  toda vez; a rodada diz qual é o arquivo. Um acrescentado quando já há mapa é um arquivo de teste
  que o mapa nunca viu rodar, que também roda a suíte inteira toda vez, dizendo qual é. Quando já há
  mapa, uma rodada assim da suíte inteira ainda acrescenta o que rodou, mas não prende o mapa à
  configuração como ela está agora: depois de uma mudança da configuração (um `phpunit.xml` que o git
  ignora entre elas), o `--affected` roda a suíte inteira toda vez, culpando a configuração, até uma
  rodada da suíte inteira terminar um teste de cada arquivo de teste; a rodada diz isso, nomeando o
  arquivo. No PHPUnit 11, um teste que encerra a rodada com `exit(0)` no último arquivo de teste a
  rodar, depois que outro teste desse arquivo terminou, deixa o mapa começar sem os testes que não
  rodaram.
- **Um arquivo de teste que usa outro arquivo de teste de outros jeitos, no `--affected`.** O mapa
  sabe que um arquivo de teste depende de outro quando a classe de teste dele estende uma classe
  desse arquivo, usa um trait dele ou tira dados de um data provider de uma classe dele
  (`#[DataProviderExternal]`), e uma mudança desse arquivo o roda. Um teste que só chama um helper da
  classe de outro arquivo de teste, ou depende de um teste de outra classe (`#[DependsExternal]`),
  não roda quando só esse arquivo muda.
- **Memória do relatório.** Depois da suíte, o processo do `sonda` junta as execuções de todos os
  workers e monta o relatório, e uma suíte grande precisa de memória ali também. Ele usa o
  `memory_limit` do `<php><ini>` do `phpunit.xml` quando esse é maior que o dele. Sem um, uma
  suíte de milhares de testes pode precisar de `php -d memory_limit=-1 vendor/bin/sonda test`.
- **SIGCHLD ignorado, sem pcntl.** Iniciado com o SIGCHLD ignorado (um processo pai pode deixá-lo
  assim, e os programas que ele inicia herdam isso), o processo do `sonda` faz o sistema recolher o
  runner quando ele termina, junto com o código de saída. Com as extensões `pcntl` e `posix` do PHP o
  Sonda volta o SIGCHLD ao padrão; sem elas, não tem como saber como o runner terminou, e diz isso,
  saindo com 1:

  ```
  The system reaped the process before Sonda could read its exit code: Sonda runs with SIGCHLD ignored, as a parent left it, and without pcntl cannot set it back to its default. Start sonda with SIGCHLD at its default, or with the pcntl and posix extensions of PHP.
  ```

- **ACLs do diretório de cache, no macOS.** O Sonda considera privado o diretório de cache só pelo
  dono e pelos bits de modo (o usuário com que roda, nada para o grupo e os outros): o PHP não lê
  ACL, e não há jeito portátil de ler sem rodar `ls -le` a cada verificação. No Linux, uma ACL que
  deixa outro entrar aparece nos bits do grupo (a máscara dela), e o Sonda recusa o diretório. No
  macOS, a ACL fica à parte do modo: um diretório de modo 0700 com uma entrada que deixa outro
  usuário ou grupo (como o `staff`) criar ou apagar arquivos nele, posta com `chmod +a` ou herdada de
  um diretório acima, é aceito. Mantenha essas entradas longe do diretório de cache e dos
  diretórios acima dele: o `ls -led` as mostra, e o `chmod -N` as tira.
- **Requisitos.** PHP 8.4 ou mais novo; PHPUnit 11.5 (Pest 3), 12 (Pest 4) ou 13 (Pest 5) no
  projeto medido. O Sonda usa a fachada de eventos do PHPUnit, que é interna, e o CI roda a suíte nas
  três versões, na mais baixa e na mais recente de cada uma.
