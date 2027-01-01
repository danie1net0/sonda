## [1.18.8](https://github.com/danie1net0/sonda/compare/v1.18.7...v1.18.8) (2027-01-01)


### Bug Fixes

* **blade:** a quebra de linha que o Blade dobra depois de um eco é reconhecida também depois de um comentário ([bd6eb5b](https://github.com/danie1net0/sonda/commit/bd6eb5b70ab72b3c003f80e2ff94d492fe5b94da)), closes [#25](https://github.com/danie1net0/sonda/issues/25)
* **blade:** o trecho sem quebra inicial é nulo, e não um texto vazio ([03971ea](https://github.com/danie1net0/sonda/commit/03971ea2d203251a4fa7ffebcf73bbb1f358adce)), closes [#25](https://github.com/danie1net0/sonda/issues/25)
* **include:** só include e require recebem a cópia instrumentada ([1e85323](https://github.com/danie1net0/sonda/commit/1e8532397e5557209177ca8626da806d1d0bcb9f)), closes [#26](https://github.com/danie1net0/sonda/issues/26)
* **instrumentation:** a condição de uma estrutura de controle conta na linha em que termina a função de seta dela ([cadb557](https://github.com/danie1net0/sonda/commit/cadb55770c852af567e74b0736843270a43912a8)), closes [#24](https://github.com/danie1net0/sonda/issues/24)
* **instrumentation:** a linha de um argumento conta onde o PHP o envia ([d62ba6e](https://github.com/danie1net0/sonda/commit/d62ba6e9ad51b05a18ad0b88b4675c5d9dcc05cc)), closes [#24](https://github.com/danie1net0/sonda/issues/24)
* **instrumentation:** a linha em que termina uma closure passada a uma chamada conta com o envio dela ([2ff68e3](https://github.com/danie1net0/sonda/commit/2ff68e3e129b66187cf2c12858a0dc389141291c)), closes [#23](https://github.com/danie1net0/sonda/issues/23)
* **instrumentation:** o goto para dentro de um if não deixa a condição como descoberta ([5c591e5](https://github.com/danie1net0/sonda/commit/5c591e533dc1df2c18e1e6474356e130f98714ad)), closes [#23](https://github.com/danie1net0/sonda/issues/23)
* **instrumentation:** o match que abre um array ou uma atribuição composta não conta a primeira linha ([ba8f755](https://github.com/danie1net0/sonda/commit/ba8f7553d86430ef7cacc5558a725ab32a480c3c)), closes [#23](https://github.com/danie1net0/sonda/issues/23)
* **instrumentation:** o retorno do arquivo conta na última linha sem quebra final ([20f76c9](https://github.com/danie1net0/sonda/commit/20f76c944f662dccdc0e8b6c85355b6da2837efe)), closes [#23](https://github.com/danie1net0/sonda/issues/23)
* **instrumentation:** o salto para depois dos catches conta na linha em que o PHP o compila ([2e01799](https://github.com/danie1net0/sonda/commit/2e0179986c4460549f6b3a39385a2300619ecaf0)), closes [#23](https://github.com/danie1net0/sonda/issues/23)
* **instrumentation:** os avisos de duas variáveis comparadas saem na ordem do PHP ([87745af](https://github.com/danie1net0/sonda/commit/87745afde0381d5359f7ba1df8a352bc6971baef)), closes [#27](https://github.com/danie1net0/sonda/issues/27)
* **instrumentation:** um comando conta onde o PHP compila o código dele ([e31348b](https://github.com/danie1net0/sonda/commit/e31348b1f1af2cb58ace88434edea581f66a50a9)), closes [#23](https://github.com/danie1net0/sonda/issues/23)
* **project:** função declarada numa condição não conta como teste ([efb60fa](https://github.com/danie1net0/sonda/commit/efb60fa4597531a6ce1f60d952ba773852816e05)), closes [#27](https://github.com/danie1net0/sonda/issues/27)

## [1.18.7](https://github.com/danie1net0/sonda/compare/v1.18.6...v1.18.7) (2026-12-14)


### Bug Fixes

* --affected junta --files ao --changed, mapa ilegível vira vazio e link de diretório sai como link ([1944082](https://github.com/danie1net0/sonda/commit/19440825bc1d20a71b01d87789079d40aa6c18cf))
* **affected:** o "N of M" conta só os testes do mapa que ainda existem ([e6b39af](https://github.com/danie1net0/sonda/commit/e6b39af81626b4aa73171a8af2df88581e7b4ce4))
* **affected:** o mapa só aprende de rodada que instrumenta o projeto inteiro ([78ab2cf](https://github.com/danie1net0/sonda/commit/78ab2cff54dc4104254c0c672560364302daf4d1))
* **affected:** os relatórios pedidos e a configuração gerada para o ParaTest não contam como mudança ([b794aa1](https://github.com/danie1net0/sonda/commit/b794aa1e686fc3af330d4400d4deac40c93dc7c7))
* **affected:** roda a suíte inteira quando um arquivo de teste da suíte nunca rodou nas rodadas que ensinaram o mapa ([9b0c689](https://github.com/danie1net0/sonda/commit/9b0c68927b5ca71f0851feffbcedccc8f518fb7b))
* **affected:** um arquivo apagado diz que foi apagado, e os motivos saem com caminhos relativos ([4a0e6c9](https://github.com/danie1net0/sonda/commit/4a0e6c91b22e5587190c3e6a50ec8343f1ba7484))
* **affected:** um arquivo que a suíte exclui ou sem o prefixo dela não é teste ([69fa936](https://github.com/danie1net0/sonda/commit/69fa9368b6698d9a0d00b90648b5af0b7c42610c))
* **affected:** uma configuração mudada desde a última rodada da suíte inteira roda a suíte inteira, mesmo ignorada pelo git ([02c8b90](https://github.com/danie1net0/sonda/commit/02c8b90a5117833bd6cbb02a39a5560e8274854d))
* **autoloader:** a cópia instrumentada sai do conteúdo do arquivo, não da data de modificação ([bd7ebf3](https://github.com/danie1net0/sonda/commit/bd7ebf3898fc41df2d3646c9de8862e2549ad722))
* **autoloader:** o arquivo que o php-parser não lê não passa por carregado antes da instrumentação ([6fd5391](https://github.com/danie1net0/sonda/commit/6fd53915a84fd77e97e1fdb2b52c337d7a1dfd5c))
* **autoloader:** o arquivo que o php-parser não lê sai como não medido ([a3b8754](https://github.com/danie1net0/sonda/commit/a3b8754b1af232d564e2bc96a98c056e81c227e5))
* **autoloader:** o código instrumentado é o mesmo que deu a chave do cache ([473ea1b](https://github.com/danie1net0/sonda/commit/473ea1bbb94b5324e8c0da55608c2223d9cb3895))
* **autoloader:** um arquivo do escopo que não compila dá o ParseError do PHP, não o erro do parser ([d4121a0](https://github.com/danie1net0/sonda/commit/d4121a0cdcc6cbf76371d0bafd1de2d4f4c496d7))
* **blade:** a cópia de análise de uma view que começa com uma quebra de linha não desce uma linha ([a4bfc36](https://github.com/danie1net0/sonda/commit/a4bfc360904784246bb1a1e225e074b2521c82db))
* **blade:** a cópia de análise tira os brancos que sobram depois da diretiva ([274a245](https://github.com/danie1net0/sonda/commit/274a245d763dad5b71aee17905b1b7f864f8e27d))
* **blade:** a cópia de uma view que termina em PHP fecha a função num bloco PHP próprio ([444a024](https://github.com/danie1net0/sonda/commit/444a024b2c2f83d5c3735199c6ffea6313626ea0))
* **blade:** a cópia instrumentada da view muda quando o compilador do Blade muda ([9a4dacf](https://github.com/danie1net0/sonda/commit/9a4dacf5a035ad1da60c04f364e632c39260ea22))
* **blade:** a diretiva com namespace leva os argumentos na construção ([2d623ef](https://github.com/danie1net0/sonda/commit/2d623ef7abaee91e63593666188da2851560cf2a))
* **blade:** a diretiva indentada não vira linha executável na cópia de análise ([ae690df](https://github.com/danie1net0/sonda/commit/ae690df274aeb22af0906827733157e4803600d7))
* **blade:** a linha compilada vai para o construto depois de um comentário ou slot de várias linhas ([8481aee](https://github.com/danie1net0/sonda/commit/8481aeee4a716370c504501087c4e6ead87b1d26))
* **blade:** a linha de continuação de um construto de várias linhas fica na própria linha ([bed6dc0](https://github.com/danie1net0/sonda/commit/bed6dc0e63675dc1e5f9ccf94d8dba364a40a3f4))
* **blade:** a view só de comentários e linhas em branco não tem linha a cobrir ([985e580](https://github.com/danie1net0/sonda/commit/985e580d82531d99ebcef008f71498604d977a2e))
* **blade:** as linhas sem marcador se alinham pelo texto entre duas construções ([c3f60c6](https://github.com/danie1net0/sonda/commit/c3f60c6ff39d09d22f7ab7742ac5bc83ee573316))
* **blade:** as views compilam numa cópia do compilador do Blade da aplicação ([9db693b](https://github.com/danie1net0/sonda/commit/9db693bf0d35ca0ee068fd53a245462105d7bc1e))
* **blade:** com view.cache desligado as views ficam de fora, com aviso ([8d728df](https://github.com/danie1net0/sonda/commit/8d728df7f6d99980ad502b0d1448848cc0a02eee))
* **blade:** numa view, o HTML só de brancos não conta linha, como na cópia de análise ([f18eaf7](https://github.com/danie1net0/sonda/commit/f18eaf7007198e3b6fa7265d1cdc8b8478fdbad1))
* **blade:** o {{-- --}} dentro de [@verbatim](https://github.com/verbatim) ou de [@php](https://github.com/php) não conta como linha de comentário ([bab30af](https://github.com/danie1net0/sonda/commit/bab30af290a86b5d76ebdaf72edcc28f1cffe3d1))
* **blade:** o enchimento da cópia de análise fica dentro do PHP que fecha a função ([f0a515e](https://github.com/danie1net0/sonda/commit/f0a515edf51c0be069f1638cdc0fd8b16121d834))
* **blade:** o HTML só desce uma linha depois da quebra que o Blade escreve em dobro após uma tag de echo, não depois de todo echo ([8aa0724](https://github.com/danie1net0/sonda/commit/8aa0724f605cd662d6eeabaaf7b1255766a28c09))
* **blade:** o layout do [@extends](https://github.com/extends) fica na linha do [@extends](https://github.com/extends) ([6cfecba](https://github.com/danie1net0/sonda/commit/6cfecba7d36db2ed2d8080398aa775aaa667e49d))
* **blade:** o mapa de linhas conta o retorno de carro sozinho como o PHP conta ([8e43a57](https://github.com/danie1net0/sonda/commit/8e43a57601aa9cb9f12a8727c6d5ab658a53ac61))
* **blade:** o marcador da diretiva escapada vai antes dos dois @ ([bd2eff6](https://github.com/danie1net0/sonda/commit/bd2eff6da1d41c20e06f1c421605c5aaf2183897))
* **blade:** o texto depois de uma tag, de um comentário ou do [@props](https://github.com/props) se alinha só depois da última linha deles ([2824c50](https://github.com/danie1net0/sonda/commit/2824c50ab3d19b0afa017d801a5f0a0fe3c9be3f))
* **blade:** o use que abre o bloco PHP não é tomado pelo de uma closure ([fb239da](https://github.com/danie1net0/sonda/commit/fb239da80df6f3a4fd9595ce199df1fae8880cd9))
* **blade:** os parênteses dos argumentos pulam os que estão dentro de um comentário PHP ([eb0e0da](https://github.com/danie1net0/sonda/commit/eb0e0dab7591ffeb5e9062b051a71944d5b1714d))
* **blade:** os parênteses dos argumentos pulam os que estão dentro de uma string ([cd0fed4](https://github.com/danie1net0/sonda/commit/cd0fed436aca21abfac11e50c7f52be3c7557971))
* **blade:** só a linha do template que termina numa tag de eco conta a quebra dobrada ([63b0e2b](https://github.com/danie1net0/sonda/commit/63b0e2b89233da87fad2ccf985d49aadcf0d278f))
* **blade:** só a tag que o Blade compila conta como componente ([ce9a1f5](https://github.com/danie1net0/sonda/commit/ce9a1f5bf626dc43f36c0eea67f5387c1de4e704))
* **blade:** um bloco [@php](https://github.com/php) ou [@verbatim](https://github.com/verbatim) é um construto só, como o Blade o guarda ([31c2bf9](https://github.com/danie1net0/sonda/commit/31c2bf9cbe456751ff254d3038ae130681c88a3d))
* **bootstrap:** mensagem em inglês quando o autoload não devolve o ClassLoader ([d267ec2](https://github.com/danie1net0/sonda/commit/d267ec25fcbfb3315c2b824152b2027b0dd47842))
* **bootstrap:** o bootstrap do projeto roda num escopo próprio, depois de registrado o salvamento da run ([cd23385](https://github.com/danie1net0/sonda/commit/cd233853854433f9296d3f013eec681e08422833))
* **bootstrap:** o filho de um teste isolado não escreve na saída de erro ([dd297c1](https://github.com/danie1net0/sonda/commit/dd297c11be4a165876c45f5819375990b5723347))
* **bootstrap:** o processo que recomeça registra uma vez só o autoloader das classes do sonda ([ba2b36b](https://github.com/danie1net0/sonda/commit/ba2b36bc18827bf920a35136dee596b0dfdcd282))
* **bootstrap:** o restart só passa sinais adiante onde o PHP tem o que o Signals precisa ([684f811](https://github.com/danie1net0/sonda/commit/684f811713a09b4a181da8b1714d49c6434fa93f))
* **bootstrap:** o teste isolado que preserva o estado global é medido ([005d374](https://github.com/danie1net0/sonda/commit/005d3742bf72918e03512bdcd9ba02c4ee232ea7))
* **bootstrap:** o teste isolado volta a ter as globais do projeto ([332a357](https://github.com/danie1net0/sonda/commit/332a3576e15102e5f4ce86b1e1edcbdce1474609))
* **bootstrap:** os processos dos testes rodam sem OPcache, que trocava o código instrumentado pelo original ([a411d12](https://github.com/danie1net0/sonda/commit/a411d1226b374e0ddda3dccb5af5fd81d2bb3530))
* **cache:** o Pattern entra na impressão digital do instrumentador ([fdbb3a8](https://github.com/danie1net0/sonda/commit/fdbb3a86531a734abe673d763b44ff6b8ebb5d8e))
* **ci:** o workflow de testes roda também quando muda o bin/sonda, os scripts, as ferramentas ou as fixtures ([4ae79e0](https://github.com/danie1net0/sonda/commit/4ae79e0a88abf30b5380077271b669a46b9eb135))
* **ci:** sem a base, a cobertura mede o src/ inteiro e a mutação muta tudo ([33e836b](https://github.com/danie1net0/sonda/commit/33e836b511338c4405d09e48b36b9eab3dfdba92))
* **cli:** --changed sem arquivo PHP alterado não mede o projeto inteiro ([29fd68c](https://github.com/danie1net0/sonda/commit/29fd68cc155cb1bbc3ca447f02631a033c8f1857))
* **cli:** a contagem dos testes afetados não passa do total contra o qual é contada ([8cf3d6b](https://github.com/danie1net0/sonda/commit/8cf3d6b5f7d5164311ee4cb08d50ecf6788c8588))
* **cli:** as listas de caminhos vão para os runners em arquivos, não no ambiente ([bfc0b8b](https://github.com/danie1net0/sonda/commit/bfc0b8be84781a1c5a77c4786e1bd5d61f46638d))
* **cli:** cada run varre os diretórios runs-* que um Sonda morto deixou no cache ([dda6b72](https://github.com/danie1net0/sonda/commit/dda6b722bdbbf4083677ee776b824f3fdc76fae3))
* **cli:** com --no-configuration a rodada não usa mais o bootstrap nem a cópia do phpunit.xml ([8d17226](https://github.com/danie1net0/sonda/commit/8d172269e0f7b9d9768c8fac8e27f87af0efbbd8))
* **cli:** com um HOME onde não cria nada, o diretório de trabalho cai no temporário ([319d8ff](https://github.com/danie1net0/sonda/commit/319d8fff45fe37436b59503b48f1d952f89f2aad))
* **cli:** Ctrl-C ou SIGTERM não deixam mais o .sonda-<hex>.phpunit.xml no projeto ([0f6cd9a](https://github.com/danie1net0/sonda/commit/0f6cd9a05946a887c7366f2b4bf6e54c6f57a2b4))
* **cli:** diz que os argumentos do runner impedem o mapa quando são o único motivo ([ef8fb4c](https://github.com/danie1net0/sonda/commit/ef8fb4c1835790302ff6e0a8e29068282ea1dafd))
* **cli:** nenhum sinal deixa no projeto a configuração gerada para o runner ([ce9b1a7](https://github.com/danie1net0/sonda/commit/ce9b1a7d6e42bf7a8cdce8ce6f0bf03f226ef50b))
* **cli:** o --affected sai de lado com --all e com grupos no lugar dos da configuração ([ab07dca](https://github.com/danie1net0/sonda/commit/ab07dcabf235f76a3f7e3d9ac3f49ef5e1fc4be8))
* **cli:** o --affected sai de lado com --no-configuration ([964344f](https://github.com/danie1net0/sonda/commit/964344ff13e7bc4e4c8a9060e1c79f20f2d733e9))
* **cli:** o --affected sai de lado quando grupos escolhem os testes e a configuração dá grupos a diretórios ou arquivos ([e5bfa94](https://github.com/danie1net0/sonda/commit/e5bfa94e58afeb5d7c55bb0c060e861cb7bf236e))
* **cli:** o --affected sai de lado quando o runner recebe as suítes a rodar ([a976c43](https://github.com/danie1net0/sonda/commit/a976c43e467913057268e5db5a964ebf40cb820a))
* **cli:** o --affected se afasta diante do --test-files-file ([962a05c](https://github.com/danie1net0/sonda/commit/962a05c5693e457a16f11b8624ca3e763b962e8f))
* **cli:** o --bootstrap dado ao runner roda encadeado depois do bootstrap do sonda ([8ff1d8e](https://github.com/danie1net0/sonda/commit/8ff1d8e3106d682ff113d0916ffae2a9ad1ef332))
* **cli:** o --bootstrap depois de -- e as abreviações não escapam do sonda ([a25a8c7](https://github.com/danie1net0/sonda/commit/a25a8c73b9caee79196437a76b12ef01699becfd))
* **cli:** o --files recusa um caminho que não existe ou que é um diretório ([f1e2cd1](https://github.com/danie1net0/sonda/commit/f1e2cd11dbb3e63cc461a26dfd2804f313263182))
* **cli:** o arquivo de configuração é lido uma vez só, como o runner o lê ([76df7db](https://github.com/danie1net0/sonda/commit/76df7db767b9d41f524ca35d61c8f2b37123b632))
* **cli:** o bin/sonda carrega as próprias classes depois do autoload do projeto ([d0d317e](https://github.com/danie1net0/sonda/commit/d0d317ea2412768452115952147c8cca8c7141bb))
* **cli:** o cache existente sob o HOME que é pulado diz por quê, e a falha do temporário também ([a07fc48](https://github.com/danie1net0/sonda/commit/a07fc485f0e9ae612336344dd57e86a7f7b3f67b))
* **cli:** o cache sob o HOME só é usado quando é do usuário que roda o Sonda ([0e9166a](https://github.com/danie1net0/sonda/commit/0e9166a0b7e95a54e4e38f6ccdb50d3c23eafbbd))
* **cli:** o diretório temporário de trabalho leva o nome do usuário que roda o processo ([8161366](https://github.com/danie1net0/sonda/commit/81613660d28acd88923874a31cf887e14444c635))
* **cli:** o dono do HOME é conferido sem criar nada no diretório de outro usuário ([605602d](https://github.com/danie1net0/sonda/commit/605602d11aa69c22d2b98a77fc2f0b9d76283c02))
* **cli:** o phpunit.xml gerado que um sinal deixou no projeto sem pcntl sai na próxima execução ([4da2dad](https://github.com/danie1net0/sonda/commit/4da2dad8c3f9b3e46368bb184221a5bc0bfde260))
* **cli:** o relatório Clover leva o nome que o PHPUnit dá ([779aa50](https://github.com/danie1net0/sonda/commit/779aa50a4aacc62d676b53a1c050d97afc8fcf8b))
* **cli:** o relatório Code Quality e a suíte gerada falham com clareza quando não podem ser gravados ([285e548](https://github.com/danie1net0/sonda/commit/285e5487680e4e63ba88a5fe0f34115ba201a72f))
* **cli:** o runner recebe o PHP_BINARY do próprio sonda, não o launcher de um sonda em volta ([ab44f6e](https://github.com/danie1net0/sonda/commit/ab44f6e8fd697b67dc73511b349d25ca53fddf7c))
* **cli:** o runner roda nos descritores do processo abertos de novo, sem apagar o que o sonda escreveu ([a7588b7](https://github.com/danie1net0/sonda/commit/a7588b7c44c4d973714b0d176ada2359077f4f9e))
* **cli:** o SIGCHLD volta ao padrão antes de o Sonda iniciar o runner ([0f98769](https://github.com/danie1net0/sonda/commit/0f987695169374332b275c7b7c9e8fd3eb42782f))
* **cli:** o Signals::available() pede todas as funções de pcntl e posix que o caminho dos sinais chama ([4111667](https://github.com/danie1net0/sonda/commit/4111667d688f48006050cbb388a3a4c864f8daad))
* **cli:** recusa a abreviação de uma opção do runner cujo valor vem à parte ([f427df4](https://github.com/danie1net0/sonda/commit/f427df4116895c197673470f4b16d5374ff48650))
* **cli:** recusa um --bootstrap encadeado que não existe antes de rodar ([49c0c96](https://github.com/danie1net0/sonda/commit/49c0c96ad687b3aa998e2dbdf4cd9a58831de18d))
* **cli:** sem HOME e num diretório temporário onde não cria nada, o sonda falha com mensagem ([5ac2007](https://github.com/danie1net0/sonda/commit/5ac2007d84b18f05b194687be54ae22a7a0576ec))
* **cli:** sem HOME utilizável, a falha do diretório temporário só manda definir HOME onde isso ajuda ([8746552](https://github.com/danie1net0/sonda/commit/8746552c71530175daa6b6865a7d78332de89047))
* **cli:** sem mapa e com argumentos para o runner, o --affected não diz que roda a suíte inteira ([b04b650](https://github.com/danie1net0/sonda/commit/b04b650056cf762c9b0a4205fcc276460ec9e781))
* **cli:** sem pcntl, o código de saída que o sistema recolheu sozinho vira erro, não exit 255 ([9f7c105](https://github.com/danie1net0/sonda/commit/9f7c105ddc8dd4f7193e90cfc3e632ef9f28f44b))
* **cli:** sem pcntl, o processo que um sinal encerrou também sai com 128 mais o sinal ([7e533ae](https://github.com/danie1net0/sonda/commit/7e533ae64920d1903eae23b01377a7b90c2ae8f8))
* **cli:** sem posix, o usuário do processo vem do /proc, e não descobri-lo não é culpa do cache sob o HOME ([e76273e](https://github.com/danie1net0/sonda/commit/e76273e6fae323c97b75890b59947370f212ee9a))
* **cli:** sem view medida, o veredito deixa as views de fora em vez de reprová-las ([ea7b34e](https://github.com/danie1net0/sonda/commit/ea7b34e4a4bb2387816cefef02166ad564004ede))
* **cli:** sinal ignorado segue ignorado, o Ctrl-C chega uma vez ao runner e a espera só se repete por sinal ([b48a903](https://github.com/danie1net0/sonda/commit/b48a9036825caef2275479de86e4dec629de4fa7))
* **cli:** só a execução da suíte inteira que rodou todos os testes renova a impressão da configuração ([34f7071](https://github.com/danie1net0/sonda/commit/34f707131b92d06c272671f607594f394d1151c8))
* **cli:** sob php artisan test o --no-configuration não tira mais o phpunit.xml da rodada ([a394379](https://github.com/danie1net0/sonda/commit/a394379aee8984651cac42a63911f32f88241da5))
* **cli:** um -c ou --configuration que aponta um diretório lê o phpunit.xml de dentro dele ([8b86e56](https://github.com/danie1net0/sonda/commit/8b86e566a96503a946c8e6d0d39cf57019631813))
* **cli:** um mapa de testes que não se salva vira aviso, sem perder a cobertura ([d76ffd9](https://github.com/danie1net0/sonda/commit/d76ffd9e33c90933a21802c243f9d0f264e3f1f9))
* **cli:** uma opção do sonda com o valor separado por espaço é recusada, não repassada ([10d2f2a](https://github.com/danie1net0/sonda/commit/10d2f2a08da79d0c5a7f608cdd06dacd6099b95a))
* **cli:** uma varredura não tira mais o lock de uma execução viva ([756f13c](https://github.com/danie1net0/sonda/commit/756f13c2957977fba93b473393fd5487ded4e228))
* cobre os branches que faltavam e mede a view Blade vazia ([c954b62](https://github.com/danie1net0/sonda/commit/c954b623a582342675df4f07d72c24f7a1a742f5)), closes [#22](https://github.com/danie1net0/sonda/issues/22)
* **filesystem:** a escrita atômica não põe no lugar um arquivo cortado ([16bfe6f](https://github.com/danie1net0/sonda/commit/16bfe6fa70e15b6be7b830a020ca58ba24541e16))
* **filesystem:** o diretório privado diz qual dos três problemas tem, com o motivo do sistema ([c770ff8](https://github.com/danie1net0/sonda/commit/c770ff86f3ddf5441a0e7ebc662b8263c50f8de8))
* **folding:** dobra as constantes das classes do próprio PHP, como o PHP ao compilar ([07ec722](https://github.com/danie1net0/sonda/commit/07ec722b36d3aeda31a30893250f6c7ddb06a5e0))
* **folding:** o operando que um ternário constante escolhe se lê sem o aviso da leitura de string ([9789514](https://github.com/danie1net0/sonda/commit/9789514602b3b09fababac868fa6c1cd92ea1d32))
* **folding:** o PHP só dobra a leitura de um elemento que ele conhece, nem com ?? a de uma chave que falta ([11c22a1](https://github.com/danie1net0/sonda/commit/11c22a1ad736a3f63e74db2f891a789bf5f1207e))
* **git:** a grafia listada sai por consulta direta, sem stat em cada entrada ([2b9ffad](https://github.com/danie1net0/sonda/commit/2b9ffad87a50144b2f6fb594d25bbe15543be93f))
* **git:** acha os arquivos com acento, aspas ou espaço no nome ([f9ae670](https://github.com/danie1net0/sonda/commit/f9ae6705bc8ba7e63e49cd7fca26b1fdff601f19))
* **git:** conta as linhas alteradas percorrendo o hunk, não pelo intervalo do cabeçalho ([599b981](https://github.com/danie1net0/sonda/commit/599b981bdc9df2041a2a900d5524361c924a869b))
* **git:** deixa de fora os links, que tomavam o lugar das linhas do alvo ([66c4532](https://github.com/danie1net0/sonda/commit/66c453274dcb032c5c6af55d164c3c1686fecb69))
* **git:** lê a saída e o erro do git juntos, sem travar com o erro cheio ([eab266a](https://github.com/danie1net0/sonda/commit/eab266a2dca727806742cc54da23f7d890fc40ca))
* **git:** lista os arquivos novos do repositório inteiro, não só os da pasta do projeto ([de1b9b6](https://github.com/danie1net0/sonda/commit/de1b9b615e09bdd1c50394545bc059d9ec869566))
* **git:** o arquivo alterado leva a grafia do diretório, como os arquivos do source ([bbdedb0](https://github.com/danie1net0/sonda/commit/bbdedb08afc24f1c15c97dfb1c1b36864e6f1639))
* **git:** o ChangedPaths também grafa o caminho como o diretório lista ([60a0ca3](https://github.com/danie1net0/sonda/commit/60a0ca392c42a02d514d66772e5853589a86538d))
* **git:** o diff do --changed não depende da configuração do git do usuário ([f8ac764](https://github.com/danie1net0/sonda/commit/f8ac76467fe4f6c2a80b1b34e9eab97af64db268))
* **git:** uma linha adicionada que começa com ++ não vira cabeçalho de arquivo ([865341b](https://github.com/danie1net0/sonda/commit/865341bbca4c075c92b52185d0c390b2aa156bf2))
* **hits:** a janela de cada teste esvazia as sondas no lugar, sem trocar o array ([7c1ce0f](https://github.com/danie1net0/sonda/commit/7c1ce0f8e223b4b8b9bb544bf14a443265bdf7cc))
* **hits:** cada tentativa de um teste repetido e cada teste aninhado na janela certa ([4ffeb08](https://github.com/danie1net0/sonda/commit/4ffeb08ce080f9e83f710fc3abdca120aa271f31))
* **hits:** deixa de fora a cobertura dos testes que o PHPUnit deixa de fora ([82756fe](https://github.com/danie1net0/sonda/commit/82756fe8041264f2217d84957bcdbd66eed16b68))
* **hits:** o backup de propriedades estáticas do PHPUnit não apaga mais as sondas do teste ([5d10458](https://github.com/danie1net0/sonda/commit/5d1045898198054e3870048f387757a0825acf12))
* **hits:** o teste que carrega um arquivo do relatório entra na lista do --covered-by ([ec0b12c](https://github.com/danie1net0/sonda/commit/ec0b12c95400cb90cfff3dc1e10e40c2d869d1a9))
* **hits:** o teste que termina sem ter começado não leva as sondas de antes dele ([eb8b767](https://github.com/danie1net0/sonda/commit/eb8b767cd234cc48d83539c53a2f5ee399d3749b))
* **hits:** um teste só fecha a janela que ele mesmo abriu ([84872d1](https://github.com/danie1net0/sonda/commit/84872d19ce05ce1f02bac1eb3fc5c1b6996fe5f7))
* **hooks:** o pre-commit deixa passar o commit que conclui um merge, com sh -e e com dash ([cedd7d7](https://github.com/danie1net0/sonda/commit/cedd7d782e5dc6c730b395c2ca9641384b60c5b7))
* **hooks:** o pre-commit devolve ao stage a cópia formatada de qualquer nome de arquivo ([4fb2c9f](https://github.com/danie1net0/sonda/commit/4fb2c9f46d7f776dd66b1d5cb305d5568c077397))
* **hooks:** o pre-commit reconhece o merge pelo MERGE_HEAD, sem escrever o ORIG_HEAD ([22dd282](https://github.com/danie1net0/sonda/commit/22dd282dd587a695b630d7c08540979f2f678036))
* **hooks:** o pre-push e o pre-commit param quando o script do Composer falha ([6f05513](https://github.com/danie1net0/sonda/commit/6f05513b31a22412d000b9de0be5a4a1648951f0))
* **husky:** o pre-commit só devolve ao stage o arquivo que estava todo no stage ([0bd73c0](https://github.com/danie1net0/sonda/commit/0bd73c0cf570079e43dcebd8724072f2ca1e592b))
* **include-wrapper:** o include sob o wrapper avisa e recusa como o wrapper do PHP ([22118ad](https://github.com/danie1net0/sonda/commit/22118ad4902713608ed7e749eb8d37580cbef03c))
* **include-wrapper:** o wrapper dos includes respeita outro stream wrapper de file:// que já estava lá ([0123159](https://github.com/danie1net0/sonda/commit/0123159220e10738c8a116be251a9a4947e92576))
* **include-wrapper:** recusa tirar o buffer de leitura, que o PHP mantém ([57e42ad](https://github.com/danie1net0/sonda/commit/57e42ad9a6a4907b23e28f6f97f96335385a14d0))
* **includes:** um argumento nomeado class: não faz do arquivo um arquivo de classe ([2453e23](https://github.com/danie1net0/sonda/commit/2453e236168a0ddc528c6087c5aa3c15d01bf755))
* **instrumentação:** a instrução marca também a linha em que começa o que o PHP avalia primeiro ([7571e16](https://github.com/danie1net0/sonda/commit/7571e16af31fb30d8a4fb052d6f9b218b6f3d5f0))
* **instrumentação:** a linha em que o PHP usa o valor de um ternário ou ?? conta sempre que ele roda ([9178fa6](https://github.com/danie1net0/sonda/commit/9178fa649abd4459989a5b50b132cbd9f59d3829))
* **instrumentação:** depois de um case que roda código, os seguintes ganham sonda de novo ([51904da](https://github.com/danie1net0/sonda/commit/51904da7fec846fdc4788a9860eaa75e55cfbd00))
* **instrumentação:** o __halt_compiler() em que o arquivo retorna ganha sonda de linha ([34d374d](https://github.com/danie1net0/sonda/commit/34d374dab8917f10f61f78d677103475f60ea039))
* **instrumentação:** o case e a condição do match que o PHP dobra ao compilar ficam sem sonda ([7446cf7](https://github.com/danie1net0/sonda/commit/7446cf782b83cbe3cfca0789eeb35a3eeb80c19f))
* **instrumentação:** o get_defined_vars(...) como callable fica como foi escrito ([3c760ca](https://github.com/danie1net0/sonda/commit/3c760ca6d301127c0c206146940294421bf1c214))
* **instrumentação:** o isset, o empty e o ?? só calam o que o PHP cala antes de um ?-> ([a12fd83](https://github.com/danie1net0/sonda/commit/a12fd83d09edf51b5b431c67ab238a1e30e06bec))
* **instrumentação:** um if com chaves não toma como seu o endif de um if interno ([d11dfd1](https://github.com/danie1net0/sonda/commit/d11dfd16014ed79b5b981cc4500fa48057a4676f))
* **instrumenter:** __COMPILER_HALT_OFFSET__ vale o offset do original também em expressões constantes ([bf664a6](https://github.com/danie1net0/sonda/commit/bf664a6afdfd4a69d6448f991c00215906137a5f))
* **instrumenter:** __FILE__ e __DIR__ viram o caminho original também em expressão constante ([c97f93c](https://github.com/danie1net0/sonda/commit/c97f93c7ba182ce24d73f0b150b86e54437a2903))
* **instrumenter:** a arrow function não dá às linhas dos braços a sonda do corpo ([997fc0d](https://github.com/danie1net0/sonda/commit/997fc0d5c9448af4dcf3a4f02a0b93cbf7e0fd80))
* **instrumenter:** a chamada a get_defined_vars fica como foi escrita, com as quebras de linha dela ([5965296](https://github.com/danie1net0/sonda/commit/5965296286ca33f19a37e4e79e9942d00a94841e))
* **instrumenter:** a chave em várias linhas trocada pelo inteiro mantém as quebras de linha ([5e72885](https://github.com/danie1net0/sonda/commit/5e72885c41c7616b7d6be35acbf767b1d6acb27c))
* **instrumenter:** a chave por inteiro inicial também vira o inteiro nas partes que o PHP dobra da condição que fecha a sequência ([df613ff](https://github.com/danie1net0/sonda/commit/df613fffe0dada5800e51da7c7c397b41f664b53))
* **instrumenter:** a condição que faz atribuição composta a um elemento ou propriedade conta também a linha onde escreve ([ee78a9e](https://github.com/danie1net0/sonda/commit/ee78a9eeff0cd67888e8070be0baef536911ca34))
* **instrumenter:** a escrita da condição de elseif e do conta, e a atribuição por referência tem a linha do que ela referencia ([98324bb](https://github.com/danie1net0/sonda/commit/98324bbd2c3d749a41481f6914e1c1190c51ef40))
* **instrumenter:** a impressão digital da cópia leva a versão do PHP e as extensões carregadas ([564bfa8](https://github.com/danie1net0/sonda/commit/564bfa84c64413f38c2d22c782e938404bc5ad39))
* **instrumenter:** a linha de uma parte que não dá código depois do match fica sem probe ([1824ea1](https://github.com/danie1net0/sonda/commit/1824ea198e1d8e34a965b29a0fcadb9d6cec018e))
* **instrumenter:** a linha do último braço não conta onde o PHP compila outro operando ou a escrita depois do valor ([c309855](https://github.com/danie1net0/sonda/commit/c3098559fd211fd30949c8bc5a2e78ccbb89f40a))
* **instrumenter:** a linha em que o PHP compila uma expressão segue o que ele de fato busca, atribui e incrementa ([930e4e1](https://github.com/danie1net0/sonda/commit/930e4e17aa16af8ac4b0fdde276e72a5967702e2))
* **instrumenter:** a operação cujo lado esquerdo o PHP dobrou na condição que fecha a sequência conta na linha do lado direito ([7b4dcc2](https://github.com/danie1net0/sonda/commit/7b4dcc20883290d650494f1ba4fd88a519aefc65))
* **instrumenter:** a probe da linha do catch vai logo depois da chave que abre o corpo ([36ff016](https://github.com/danie1net0/sonda/commit/36ff0169ac4a144e12a6a0759772d87043da9d64))
* **instrumenter:** a sonda da linha em que termina um ternário, um ?? ou um match roda depois do primeiro operando ([b808274](https://github.com/danie1net0/sonda/commit/b808274e052df04a9f697c994e6dd8714a3bf069))
* **instrumenter:** a sonda de um operando avaliado só em parte dos caminhos não dispensa a da linha ([f7168e4](https://github.com/danie1net0/sonda/commit/f7168e4b359f7cbf312f365ed0740cc69159aea9))
* **instrumenter:** a sonda de uma condição fica na linha do primeiro código que o PHP compila ([4f814d4](https://github.com/danie1net0/sonda/commit/4f814d439bc42999d3bdd2e17e0e2adee221bfac))
* **instrumenter:** a sonda depois do match pega a linha em que ele termina, a última de uma função aninhada e o resto de um echo ([76dcb1e](https://github.com/danie1net0/sonda/commit/76dcb1e0fc55a46dd790a9c3830e041c6cf1a050))
* **instrumenter:** as condições de switch e match dobram com os nomes e o contexto que o PHP tem ao compilar ([e2d4e3e](https://github.com/danie1net0/sonda/commit/e2d4e3ebbe7778e1603e3daadc1834da80352636))
* **instrumenter:** as condições de switch e match seguem o que o PHP dobra ao compilar ([b4a9be0](https://github.com/danie1net0/sonda/commit/b4a9be0ecbda9172efd6ae07c3bdb13787a42abe))
* **instrumenter:** as linhas de fechamento depois de um match contam quando a expressão dá o valor, não logo depois do match ([916db05](https://github.com/danie1net0/sonda/commit/916db05a947563b3b36c19efea51f3d5942c0a80))
* **instrumenter:** as linhas onde a expressão continua depois de um match ganham uma sonda ([eeb9821](https://github.com/danie1net0/sonda/commit/eeb982135dff4965faa2f58b4de1d1a81b88cd50))
* **instrumenter:** as partes dobradas da condição só levam a linha do sujeito por onde o PHP dobra ([ccd1c2d](https://github.com/danie1net0/sonda/commit/ccd1c2d55c8f501fb6fd6a882ef64bfb252c4a8f))
* **instrumenter:** cada constante de uma declaração dobra com as que vêm antes dela na mesma declaração ([ceead45](https://github.com/danie1net0/sonda/commit/ceead459f3fdb3f5a48b9ee5ad7503f38a85510e))
* **instrumenter:** chaves e else sintético de corpo sem chaves terminado em ?> vão antes da tag ([b45f374](https://github.com/danie1net0/sonda/commit/b45f3745712d4e1b89705a7d1c4868718aeb1ddf))
* **instrumenter:** corpo de ';' sozinho antes de else ou elseif ganha a sonda depois do ':' ([b23d62a](https://github.com/danie1net0/sonda/commit/b23d62afea94b4f207d916115b6add9fb628fffb))
* **instrumenter:** corpo só com comentário ganha a probe de resultado do corpo vazio ([e4910fc](https://github.com/danie1net0/sonda/commit/e4910fc75511f7ce10b40ec72606afb3d03deb56))
* **instrumenter:** função aninhada numa linha só não tira linhas da arrow function ([978bc39](https://github.com/danie1net0/sonda/commit/978bc39d3cf006a22e5afe9f11b986922ae3650a))
* **instrumenter:** no modo rápido, a referência local vem logo depois da chave da função ([1a65106](https://github.com/danie1net0/sonda/commit/1a65106fd9a1a058fbe271880f6e63cdc37119a6))
* **instrumenter:** o corpo de uma closure dentro de uma expressão constante ganha sondas ([a20db67](https://github.com/danie1net0/sonda/commit/a20db67e3d8d9df1db3d1ecd37740d6f75b5f998))
* **instrumenter:** o corpo que só declara ganha a sonda do próprio resultado ([d1b865e](https://github.com/danie1net0/sonda/commit/d1b865ef9d02df6795b15333312375c0aea33506))
* **instrumenter:** o fn& reescrito não avisa da variável ausente nem captura as de classe anônima ([8566789](https://github.com/danie1net0/sonda/commit/8566789fedcc5c4fd3293001c84f4e59e24489ba))
* **instrumenter:** o HTML que começa com linhas em branco conta na linha em que o texto começa ([a450c6d](https://github.com/danie1net0/sonda/commit/a450c6dade93552ae7fb89978edcf067c2414715))
* **instrumenter:** o HTML que começa com quebra de linha não empurra as linhas seguintes ([47d15d6](https://github.com/danie1net0/sonda/commit/47d15d6d70703d6c8645f116bd337e6cc68e51b3))
* **instrumenter:** o lado direito de um ??= que a instrução só atribui não usa a linha em que termina ([29b320c](https://github.com/danie1net0/sonda/commit/29b320c9cf2ca0855dd4b35b60ebc67b6b12d702))
* **instrumenter:** o literal de uma atribuição composta a uma variável tem código na própria linha ([eee0791](https://github.com/danie1net0/sonda/commit/eee07913b870a2321507628ca4e526fb0500610d))
* **instrumenter:** o offset de string que só começa com um inteiro dobra sem o aviso da execução ([7daf7c9](https://github.com/danie1net0/sonda/commit/7daf7c9531711bdeb7c2edfe3068eeedc9fc2209))
* **instrumenter:** o operando à esquerda de um pipe é usado na linha em que dá o valor ([4201f81](https://github.com/danie1net0/sonda/commit/4201f819986bbcfdc8030c7384beab27623245a5))
* **instrumenter:** o operando que um ?? dobrado escolhe sai da leitura do próprio ?? ([cdc884d](https://github.com/danie1net0/sonda/commit/cdc884dcde9c345f81fe844f80c7751131c6ee7a))
* **instrumenter:** o RawBlock entra nas fontes da impressão digital ([defa6b1](https://github.com/danie1net0/sonda/commit/defa6b1f403a30098a19378cdfd6fa1f5710d2c8))
* **instrumenter:** o static que começa de match, isset, new e afins ganha sondas ([208557c](https://github.com/danie1net0/sonda/commit/208557ca96f3613bbef7ab2da927f542b4e86d86))
* **instrumenter:** o sujeito de um switch e o valor de um instanceof de classe dinâmica são usados na linha do que vem depois ([503dc51](https://github.com/danie1net0/sonda/commit/503dc51a8307f96bc5afb5e7a191eecbb99e24cb))
* **instrumenter:** o último braço de um match, e o fim de um ternário ou ??, só contam com o valor onde o PHP o usa naquela linha ([8f42039](https://github.com/danie1net0/sonda/commit/8f420394ed489ef12653d6f3080505714ce798e5))
* **instrumenter:** o use da arrow function por referência sai depois do ) dos parâmetros ([ecb008d](https://github.com/danie1net0/sonda/commit/ecb008d8c3a27a876964de7340828a95397696e7))
* **instrumenter:** os nomes de onde o código está dobram com os valores que o PHP dá ([80a5a40](https://github.com/danie1net0/sonda/commit/80a5a403a363526a4d143adaf1d3e3c3768acb88))
* **instrumenter:** por nome de classe só dobram as constantes públicas, e nenhuma depreciada ([9a57fb3](https://github.com/danie1net0/sonda/commit/9a57fb35e1d94083ef42219b67ed42ec6d816e3f))
* **instrumenter:** reescrita por referência troca só a seta e mantém parênteses e quebras de linha ([cdf27e1](https://github.com/danie1net0/sonda/commit/cdf27e17371f728e9ec131c6426241261d1a1d1e))
* **instrumenter:** sonda nos hooks de parâmetro promovido e no static que começa de código ([010457c](https://github.com/danie1net0/sonda/commit/010457c2f4b25a642d6a7d3cdde62fc4e472f721))
* **instrumenter:** um ?-> na classe de uma propriedade estática do isset fica silencioso ([58339bc](https://github.com/danie1net0/sonda/commit/58339bca7b03119bdd76eee03d393ccbccfb5caa))
* **instrumenter:** um if conta na linha em que o PHP compila a condição, que um operador unário toma do operando ([9f16394](https://github.com/danie1net0/sonda/commit/9f163948fd9247d7dff50fdb9ad43b96b703505a))
* **instrumenter:** um ternário aninhado sem parênteses fica para o PHP, como código que não analisa ([100fbc2](https://github.com/danie1net0/sonda/commit/100fbc2957b66bd649ebebd2f38659d98db433a9))
* **instrumenter:** uma constante do PHP que guarda um resource, como STDIN, não dobra ([3ff653e](https://github.com/danie1net0/sonda/commit/3ff653ec1e9db19058510dc58c2f98c2a5ffcd68))
* **instrumenter:** uma linha só de parênteses ou colchetes depois de um match não tem código ([cec4ca0](https://github.com/danie1net0/sonda/commit/cec4ca03677f236c29ef328754955263c8497260))
* **isolamento:** o filho de um teste isolado só instrumenta o que o pai instrumentou ([31c10d1](https://github.com/danie1net0/sonda/commit/31c10d1369b8de7832336e93eecf3f0b97a39cbe))
* **mutação:** o escopo inteiro passa --everything ao Pest ([46460d4](https://github.com/danie1net0/sonda/commit/46460d475c099957fe8d169bf4bb5590dff35040)), closes [#20](https://github.com/danie1net0/sonda/issues/20)
* **mutação:** o portão compara com a base de merge e muta o que os testes alterados cobrem ([ac4928d](https://github.com/danie1net0/sonda/commit/ac4928dcc9263ef205a84bf8f5a27161490f6c70))
* **mutação:** o portão muta o arquivo de nome fora do ASCII ([324511a](https://github.com/danie1net0/sonda/commit/324511a0b2bafea6055e19301b5f4bcd3f58176e))
* **mutação:** o portão prefere o PCOV e avisa antes de cair no Xdebug ([66f9d3b](https://github.com/danie1net0/sonda/commit/66f9d3b007c0c0f35cfb6de5df91b09f17816173))
* **mutação:** o processo que roda os mutantes não tem limite de memória ([8f38185](https://github.com/danie1net0/sonda/commit/8f381855a531492e7227ea24b83f77234fd03045))
* **mutation:** cada mutante roda com no máximo 1 GB de memória ([3e8e73b](https://github.com/danie1net0/sonda/commit/3e8e73ba8c7eecf935c78f71b8fb01542c26e21d))
* **mutation:** o mutante de uma linha coberta por muitos testes passa a rodar esses testes ([6d6774a](https://github.com/danie1net0/sonda/commit/6d6774a58862bbfe46c4560c44abfd96e46359ba))
* **phpunit:** com --disable-coverage-targeting o teste com #[CoversNothing] conta ([f45bf18](https://github.com/danie1net0/sonda/commit/f45bf186c7e85c6956760722df272bde780c7f4d))
* **phpunit:** o registro do teste guarda o arquivo da classe, não o do método herdado ([0082ef9](https://github.com/danie1net0/sonda/commit/0082ef9a1d4eaa9e6d082473a7ef0215963afb22))
* **phpunit:** o teste arriscado por rodar código fora dos alvos fica fora da cobertura ([839393a](https://github.com/danie1net0/sonda/commit/839393ae496a8c371282ddb713a4f602c9c2601b))
* **phpunit:** o teste cujo setUp() dá erro fica com o que rodou ([0fe2803](https://github.com/danie1net0/sonda/commit/0fe2803b4e6278b050f02d713faa5ddb166e954c))
* **phpunit:** o teste que o PHPUnit 13 repete abre a janela antes das tentativas ([7732f16](https://github.com/danie1net0/sonda/commit/7732f1628fd1bc437408846db0fa114afa785102))
* **phpunit:** um teste isolado em processo próprio passa a contar o que executou ([e5feb97](https://github.com/danie1net0/sonda/commit/e5feb977589bebb67cf913ea2f35255e6162fdd1))
* **prepend:** um PHP iniciado sem as variáveis do sonda roda sem a interceptação ([d541a2f](https://github.com/danie1net0/sonda/commit/d541a2fe8929cf8372cde73cb408226f2b0ea58f))
* **project:** `--colors=` e `--coverage-text=` não levam o argumento seguinte ([64b467b](https://github.com/danie1net0/sonda/commit/64b467b1947471a4e81ff05b35352cf702817b7c))
* **project:** `new readonly class` e `new #[Atributo] class` contam como classes anônimas ([3a8779d](https://github.com/danie1net0/sonda/commit/3a8779d5857d7ad27f748f8b9a67204595e02c7f))
* **project:** a busca das views passa por cima da pasta que não pode abrir ([c0d0ac6](https://github.com/danie1net0/sonda/commit/c0d0ac62468e119662c66663d5b923c31e1f9764))
* **project:** a suíte gerada para vários caminhos em paralelo usa os sufixos da linha de comando ([ffc2e79](https://github.com/danie1net0/sonda/commit/ffc2e7913d34d74a3498343ac30638720ec2f8f1))
* **project:** a suíte gerada roda mesmo com defaultTestSuite e --testsuite do projeto ([25f890a](https://github.com/danie1net0/sonda/commit/25f890ab835a4e33daf33a629cbe75a173691c4b))
* **project:** as opções com valor do PHPUnit 13.5 não viram caminho de teste ([f072608](https://github.com/danie1net0/sonda/commit/f0726086f383d283467b33e1cf39a93dd904a315))
* **project:** as opções de valor do Pest e do ParaTest que faltavam, e o --shard opcional ([3c35907](https://github.com/danie1net0/sonda/commit/3c35907d699a663e33061e0eeebc3c9d0e678347))
* **project:** as views de packages/<vendor>/<nome> entram, e vendor/ e node_modules/ ficam de fora em qualquer nível ([83dd6f4](https://github.com/danie1net0/sonda/commit/83dd6f44b45858b1222a409cfa00bf57320f665c))
* **project:** cada configuração tem o seu mapa de testes, e uma rodada com -c não poda o do projeto ([9d1b402](https://github.com/danie1net0/sonda/commit/9d1b4025ace461c9bd90855e5034913058a9b786))
* **project:** cada diretório da suíte gerada leva o sufixo da própria suíte ([b63823d](https://github.com/danie1net0/sonda/commit/b63823df42b790e3ddde9b8b267a25cdd8225bef))
* **project:** código que roda fora dos testes faz a suíte inteira rodar no --affected ([3029e1b](https://github.com/danie1net0/sonda/commit/3029e1bfcddcc2a636a4491964b586c16966d245))
* **project:** lista os arquivos de teste pelo iterador de arquivos do PHPUnit ([20fe1ce](https://github.com/danie1net0/sonda/commit/20fe1ce0a133c243fb21f1d3c1c5af2df7a36bc2))
* **project:** o --affected não manda ao runner um teste que o mapa conhece mas já não existe ([d2adb56](https://github.com/danie1net0/sonda/commit/d2adb5689d3020ccbf79e1f381ff6dcc1732cfcb))
* **project:** o --affected reconhece os testes pelo caminho real e pelo sufixo de cada suíte ([bf505be](https://github.com/danie1net0/sonda/commit/bf505be6c4822eb3b0b9e637463edd9c506a04a0))
* **project:** o --affected roda os arquivos de teste que estendem um arquivo de teste alterado ([cd293a3](https://github.com/danie1net0/sonda/commit/cd293a32bd26b347fbd23e44c274148bacb09eec))
* **project:** o --affected sempre roda os testes que o phpunit.xml põe no grupo arch ([bbb060b](https://github.com/danie1net0/sonda/commit/bbb060b6497a97c9d99172d4cd0e8dd7e7a46e57))
* **project:** o --affected sempre roda um teste de arquitetura e um que não atingiu sonda nenhuma ([eb94087](https://github.com/danie1net0/sonda/commit/eb940871fe65c1ac7957998cd327d2588b621b64))
* **project:** o mapa começa da execução das suítes que defaultTestSuite escolhe ([868bdef](https://github.com/danie1net0/sonda/commit/868bdefd813e9590b604f83bc053e2c6cb8ce1fa))
* **project:** o mapa de testes é um array simples, validado ao ler, sem objeto nem aviso ([2fa15e4](https://github.com/danie1net0/sonda/commit/2fa15e418199368edd15d0c76479f6ff27bae83c))
* **project:** o mapa de testes guarda o formato e um mapa antigo é montado de novo ([c9b031e](https://github.com/danie1net0/sonda/commit/c9b031ec8b3e27a70be8ba9ce469824578d96c64))
* **project:** o mapa de testes só começa de uma rodada que rodou todo arquivo de teste ([0fb3b28](https://github.com/danie1net0/sonda/commit/0fb3b2875df88555ea3f6a294d9b95d6f500b1b8))
* **project:** o mapa e o --affected conhecem só os arquivos de teste que a suíte inteira roda ([3340826](https://github.com/danie1net0/sonda/commit/33408263a88d6f8c6e8c067e935cab2eaf4de149))
* **project:** o mapa guarda os arquivos que um teste só carregou ([cd206d3](https://github.com/danie1net0/sonda/commit/cd206d364adf74f0c871770fdc28b8a79ec06c07))
* **project:** o Pest.php de configuração não conta como arquivo de teste que não terminou ([7c3114a](https://github.com/danie1net0/sonda/commit/7c3114a8f9f3d0fb041822be746893f7734c8536))
* **project:** o sonda mede exatamente os arquivos que o PHPUnit mede no <source> ([4ca283d](https://github.com/danie1net0/sonda/commit/4ca283d59d0cc9b2277ac44e2c2f492dc7c5f68e))
* **project:** o teste que só carregou um arquivo cujo código algum teste roda fica no mapa ([71ecdee](https://github.com/danie1net0/sonda/commit/71ecdeee7534d28107bb68cad393f523f833f640))
* **project:** os arquivos de <source><include><file> entram no escopo ([18fdcd0](https://github.com/danie1net0/sonda/commit/18fdcd0068bcef28e46701e62b2c1ade98a0bad7))
* **project:** os diretórios das suítes vão ao iterador do PHPUnit como a configuração os escreve ([0c728ab](https://github.com/danie1net0/sonda/commit/0c728ab1205bd020f25adcdfd0fe7fe7e867f5c8))
* **project:** os testes da suíte inteira deixam de fora o que o phpVersion pula ([c83697b](https://github.com/danie1net0/sonda/commit/c83697bc3206431351612d7c026292fbfb1346dc))
* **project:** recusa a abreviação com valor junto das opções cujo valor o Sonda lê ([ad988e3](https://github.com/danie1net0/sonda/commit/ad988e360b300f71e84c7e31103c05ea483d39e2))
* **project:** só uma rodada da suíte inteira que passa começa o mapa de testes ([ec9fb12](https://github.com/danie1net0/sonda/commit/ec9fb1293293ce36672bd3da47be2888186d688a))
* **project:** um arquivo do Pest com um enum ou um trait ao lado dos testes declara testes ([8e3dd60](https://github.com/danie1net0/sonda/commit/8e3dd60fa8ae5b190afcc705da878bec3dd28746))
* **project:** um diretório excluído só sai inteiro se cobre todo sufixo incluído ([bc0cbc3](https://github.com/danie1net0/sonda/commit/bc0cbc3322296c264a9df32ca88dc0feebe53047))
* **project:** um mapa de testes com propriedade do tipo errado carrega vazio ([e128fad](https://github.com/danie1net0/sonda/commit/e128fad3aa9e35876bcab05ce781978772e25ffc))
* **project:** uma rodada parcial só acrescenta ao mapa de testes, nunca tira ([4507002](https://github.com/danie1net0/sonda/commit/4507002911bc2c3e5626bebde8021963ec0af56c))
* **report:** a linha inalcançável, nula no php-code-coverage 14, não derruba o relatório ([637779e](https://github.com/danie1net0/sonda/commit/637779efa48667e4a8a92da7180bc4073d8660fe))
* **report:** a linha nula do php-code-coverage 14 passa pela camada de versão ([80ceb26](https://github.com/danie1net0/sonda/commit/80ceb266bfe397858105ed52f86feefd852bcd9a))
* **report:** a lista dos arquivos de código passa por cima do diretório que não pode abrir ([5f2c8fd](https://github.com/danie1net0/sonda/commit/5f2c8fd3ec2067f307c4046b3b566d5f27838176))
* **report:** a mutação do SourceFiles não depende da ordem em que o disco lista a pasta ([a14fb23](https://github.com/danie1net0/sonda/commit/a14fb23bda7cd97509162ea7bc27a268221056f8))
* **report:** as linhas de código de uma view são as do template ([a1d375e](https://github.com/danie1net0/sonda/commit/a1d375e1755f64836ff8df8252f763f85fa3cc58))
* **report:** cada lacuna do Code Quality tem um fingerprint próprio, mesmo na mesma linha ([39c3412](https://github.com/danie1net0/sonda/commit/39c34126f05bfbedadf4e1927d53ba679ca40b47))
* **report:** com --covered-by, só entra na lista de testes quem executou algo do relatório ([0d54171](https://github.com/danie1net0/sonda/commit/0d541710bbb37dc76e9a195a730f1c56bc911cb7))
* **report:** o analisador das views fica na chave em que o relatório o pede ([1cb9fba](https://github.com/danie1net0/sonda/commit/1cb9fba70f3a5544dd0adb5d8921c8a3f5b4129e))
* **report:** o ramo de uma view vai da menor linha do template das suas pontas à maior ([e189fbb](https://github.com/danie1net0/sonda/commit/e189fbbea7fe4c952dd44d7d08f806e9723ea50a))
* **report:** o report.php deixa de fora e avisa dos arquivos que o php-parser não lê ([51701d6](https://github.com/danie1net0/sonda/commit/51701d6d7f6a2840ece7adda01891a53efce0ee5))
* **report:** o report.php termina com a mensagem, não com fatal, quando a run não se lê ([4840e91](https://github.com/danie1net0/sonda/commit/4840e914421b90f2cfa1ac7dbf1aee39e149ef23))
* **report:** out_hit marca aresta tomada com 0 ou 1, como a 14.6 tipa ([5ed15f1](https://github.com/danie1net0/sonda/commit/5ed15f19ccf95bf6a165fbec9952038f8491046e))
* **report:** pula link quebrado ao listar o código-fonte e tira a duplicação dos caminhos relativos ([491c14b](https://github.com/danie1net0/sonda/commit/491c14bde129ed82a161046bc5cca2ed9b574d89))
* **report:** um arquivo conferido sem nó no relatório reprova o veredito como não medido ([4016403](https://github.com/danie1net0/sonda/commit/4016403e5445599bc62261dcef99fcbbebd029d6))
* **report:** um arquivo que o php-parser não lê falha a verificação em vez de passar como coberto ([44bc9ce](https://github.com/danie1net0/sonda/commit/44bc9ceabf8191d062d75aad1fc8c72d25ace38b))
* **report:** um caminho fora do UTF-8 não derruba o relatório de Code Quality ([163f7fb](https://github.com/danie1net0/sonda/commit/163f7fbf719c57337aa9d84d781f69ca48e7b83a))
* **restart:** o filho de um teste isolado não requer de novo o prepend nem o binário do PHPUnit ([50808ba](https://github.com/danie1net0/sonda/commit/50808baf53e0c7bed5adb61aee0003b9386f5c20))
* **restart:** o lançador dos workers leva o nome do PHP e do prepend que roda ([4a7ec6c](https://github.com/danie1net0/sonda/commit/4a7ec6c6e2d9b021bab23eab53fdd52b73b66cd5))
* **restart:** o processo iniciado de novo espera o runner pelo Signals ([4b28c8d](https://github.com/danie1net0/sonda/commit/4b28c8d66e2ae4b046ca97050590bbc6dbf2bd5c))
* **restart:** o processo reiniciado como filho recebe os sinais que encerram um comando ([db51d9f](https://github.com/danie1net0/sonda/commit/db51d9f6d77407f90823151af8a9bb3452ec2b85))
* **restart:** o processo reiniciado mantém o -d, o -c e o -n do PHP que o iniciou ([1b9140e](https://github.com/danie1net0/sonda/commit/1b9140e8e7c9e9e583753046222a6f53c65fa10e))
* **restart:** os valores do -d vão entre aspas, que o leitor de ini lê como são ([eda5304](https://github.com/danie1net0/sonda/commit/eda530444c88202c267197cf38659c46a1a8661d))
* **run:** a execução se salva inteira ou não se salva ([3805bf1](https://github.com/danie1net0/sonda/commit/3805bf1782c01df41955e0f77c5254b85af68152))
* **run:** acha as runs de um diretório com [, * ou ? no caminho ([6e9db2a](https://github.com/danie1net0/sonda/commit/6e9db2ab4f46620808238363d2cc0e2c1fba2a6c))
* **run:** junta as rodadas de um diretório pelo número do processo ([7ddc83a](https://github.com/danie1net0/sonda/commit/7ddc83a566f29b6aa2965fee9f0737e0bfbbb6c4))
* **runner:** sob o artisan, --without-tty vai logo depois de test ([a2bb2fc](https://github.com/danie1net0/sonda/commit/a2bb2fcbc57ed952f1f3b6a3daaef0888dc364b8))
* **run:** o teste isolado cujo resultado o PHPUnit descarta não cobre nada ([21d91d9](https://github.com/danie1net0/sonda/commit/21d91d9c38e220e63830d59a811290fcf4ada21a))
* **run:** um run salvo pelo sonda 1.0 a 1.10 dá a mensagem de outra versão ([66d5d22](https://github.com/danie1net0/sonda/commit/66d5d226d1c4c5712b03a3c3c17623a4e232d219))
* **self-coverage:** acha os lançadores da cópia num cache com [, * ou ? no caminho ([4587398](https://github.com/danie1net0/sonda/commit/458739875ce47b76844340dbd558924025e65ea7))
* **self-coverage:** o cache das rodadas fica em build/self-coverage, fora da cópia apagada ([adb7bbe](https://github.com/danie1net0/sonda/commit/adb7bbeba2447c8bfaf01cb063e61674bf001cc0))
* **settings:** a lista separada por PATH_SEPARATOR volta a valer, e um caminho fora do UTF-8 não derruba o comando ([8b11d04](https://github.com/danie1net0/sonda/commit/8b11d04fa5bd968ac8dbff9fada48ac75da0aef0))
* **settings:** as listas de caminhos vão em JSON, que um dois-pontos no caminho não corta ([51decfa](https://github.com/danie1net0/sonda/commit/51decfa9ae935641c4e75f7ac3826cfc8aa99537))
* **test-map:** diz quando uma rodada da suíte inteira não prende o mapa à configuração ([0ef3f84](https://github.com/danie1net0/sonda/commit/0ef3f8480cb686f3ea588e5fabd2c74419dc9f60))
* **tools:** o lint-corpus.php confere a sintaxe com o mesmo PHP que instrumenta ([ced2ece](https://github.com/danie1net0/sonda/commit/ced2ece39b91c94ffc3231f69cca8c216ce3a736))
* **tools:** o resumo do compare-with-xdebug.sh volta a trazer a cobertura do Sonda ([47c09d1](https://github.com/danie1net0/sonda/commit/47c09d1e55d7f6bdddbe7988959c25000ce4a281))
* **tools:** o self-coverage remove a cópia instrumentada quando um sinal o interrompe ([9a8c2e1](https://github.com/danie1net0/sonda/commit/9a8c2e1ff56d8f8466c25533090ab6899920b6c2))
* **visitor:** ${'GLOBALS'} e ${'this'} contam como $GLOBALS e $this na linha de uma leitura ([393bc85](https://github.com/danie1net0/sonda/commit/393bc856804aa475854f1074637f64f029325da5))
* **visitor:** a arrow function num array ou operando de ternário, `??` ou match conta a linha onde termina ([2c1f713](https://github.com/danie1net0/sonda/commit/2c1f713f44dcfcc8f9d94dc25ae6ad32a614c371))
* **visitor:** a atribuição composta a uma variável que o PHP busca não leva a linha do heredoc ([67c3827](https://github.com/danie1net0/sonda/commit/67c38274eeebc7cb76b4c38d6d73410dee93d1cf))
* **visitor:** a chamada de uma função dentro do próprio corpo é resolvida ao rodar, como no PCOV ([aa09193](https://github.com/danie1net0/sonda/commit/aa091932bf364bb3e43ee7ecb4194cb6b10de6f7))
* **visitor:** a chamada do valor de uma expressão conta na linha do ( dos argumentos ([910f62c](https://github.com/danie1net0/sonda/commit/910f62c2a08769d9fe64e1c24d3eb42a1ea14ee3))
* **visitor:** a chamada estática que o PHP não resolve ao compilar conta a linha onde termina a arrow function ([f7ec877](https://github.com/danie1net0/sonda/commit/f7ec8773e1963187b0cadbddd7d03d4499f1c1fe))
* **visitor:** a closure cuja última instrução conta na linha do fim não ganha outra sonda ali ([ba7b4e7](https://github.com/danie1net0/sonda/commit/ba7b4e73ea38fc77ea61745f9ad7173c9357c8e0))
* **visitor:** a closure ou a classe anônima de uma linha não tira as linhas em volta da instrução ([bf60b58](https://github.com/danie1net0/sonda/commit/bf60b585b77e5cd9d3b539bcb77d1a8ad5b602d6))
* **visitor:** a comparação da última condição dobrada de um match conta só quando o match a avalia ([6e91f25](https://github.com/danie1net0/sonda/commit/6e91f2528fca3d06cd6f3b847f47b6fb997e6e68))
* **visitor:** a concatenação de literais com que a arrow function termina fica na linha do rótulo ([6f48c0b](https://github.com/danie1net0/sonda/commit/6f48c0bafcac352c70b22ec0de7de50d917880b1))
* **visitor:** a condição do do-while que o corpo não alcança, a closure dentro de código morto e o namespace depois de um return ficam sem linha, como no PCOV ([283f21d](https://github.com/danie1net0/sonda/commit/283f21d9aba37a936de38a4dd6bd700903e34c44))
* **visitor:** a constante do arquivo dentro de uma chave trocada não é trocada de novo ([8ea2b3a](https://github.com/danie1net0/sonda/commit/8ea2b3a066f72ddd176471808d0c17c746df9470))
* **visitor:** a desestruturação e o inicializador estático tomam o valor na linha onde termina a arrow function ([9b67d18](https://github.com/danie1net0/sonda/commit/9b67d18f39178d140e46353dea61f52858f3dec2))
* **visitor:** a função com que uma arrow function ou um return termina dá a linha em que termina ([40eedb8](https://github.com/danie1net0/sonda/commit/40eedb80eff71fedca0b1813e1fea9beeffea34f))
* **visitor:** a função que termina num match não conta a linha do `}`, e a chamada no lugar conta a linha em que ela acaba ([be92366](https://github.com/danie1net0/sonda/commit/be92366ec6158113c56f48f9ae7d92699114d1ba))
* **visitor:** a função sem frame só sem argumento nomeado ou desempacotado, e com nome sem qualificação num namespace ([4ba0b72](https://github.com/danie1net0/sonda/commit/4ba0b722c092b3e8f17861eff8c778093764d266))
* **visitor:** a instrução morta que cria uma closure que roda até o fim só dá a linha onde ela termina, como o PCOV ([87202d0](https://github.com/danie1net0/sonda/commit/87202d0f524abb97bbed40295916f4985eae8e84))
* **visitor:** a instrução que o PHP compila sem código não conta linha nenhuma ([14c1f04](https://github.com/danie1net0/sonda/commit/14c1f04c2fa7f8be1ccade493c7010b7f35364d8))
* **visitor:** a linha do CHECK_UNDEF_ARGS volta a contar depois da closure de uma linha, como no PCOV ([1f2f02e](https://github.com/danie1net0/sonda/commit/1f2f02e3ef0dfb9dc032d78179b6e1e09b81ca66))
* **visitor:** a linha do valor de um heredoc em que a expressão termina, e o heredoc sob @ ou num array dobrado ([7269800](https://github.com/danie1net0/sonda/commit/726980001667fc31a4a19af91865f6f07f76ecf8))
* **visitor:** a linha em que um && ou || de várias linhas termina conta sempre que ele dá valor ([79689b1](https://github.com/danie1net0/sonda/commit/79689b1a6d34b8d536860b7dd60f3e5dc4e2f253))
* **visitor:** a linha onde termina uma função que um operador ou um yield toma sem chamar ([abaea7f](https://github.com/danie1net0/sonda/commit/abaea7fd3156fe607587b4441acff38c6276f8af))
* **visitor:** a linha que o PHP dá ao valor de um heredoc ou nowdoc em mais lugares ([dab52d8](https://github.com/danie1net0/sonda/commit/dab52d83d24f52c01534dedd499111542aff3138))
* **visitor:** a string interpolada de duas partes dá código na linha da segunda, onde o PHP junta as duas ([8109ef6](https://github.com/danie1net0/sonda/commit/8109ef6306d6fd1fb5de7dbc0a6052ac9e004286))
* **visitor:** a última linha da closure que tira a primeira da instrução conta quando o PHP chega ao fim dela ([92341d7](https://github.com/danie1net0/sonda/commit/92341d743d154f176e3023cdf94561f98c79d761))
* **visitor:** a variável estática só fica sem sonda quando o PHP dobra o valor inteiro ([0d476a1](https://github.com/danie1net0/sonda/commit/0d476a1c026918277f0d872a9be6dff2498a09f8))
* **visitor:** argumentos desempacotados, interfaces e classes carregadas na decisão da chamada resolvida ([8fc7c2a](https://github.com/danie1net0/sonda/commit/8fc7c2aaf1e82d31a476b653bea70db67944cd7a))
* **visitor:** as linhas de uma concatenação de literais não contam, só a do token depois dela ([4fd717c](https://github.com/danie1net0/sonda/commit/4fd717c0c2d27483d72ad207ed2b2bfb6209bd7a))
* **visitor:** as linhas seguintes das condições e do corpo da arrow function com closure de uma linha seguem o PCOV ([ada03d6](https://github.com/danie1net0/sonda/commit/ada03d60777ba64dbe47b7800de81bc98281e3a2))
* **visitor:** as variáveis de um static depois da primeira contam nas linhas delas ([31e031c](https://github.com/danie1net0/sonda/commit/31e031c630ceaec9ee384d969caad0e883315c40))
* **visitor:** conta a linha onde termina uma arrow function passada a uma chamada, onde o PHP continua a chamada ([3698c3d](https://github.com/danie1net0/sonda/commit/3698c3d947bb90fea49ff12ed636ce623ce3c28f))
* **visitor:** dá linha ao membro de um `?->` em linha própria e ao resto de um corpo que começa na declaração ([48a3f5f](https://github.com/danie1net0/sonda/commit/48a3f5fce9e1d67ee6e98c0b4f001aa238e76102))
* **visitor:** depois do SEND_VAR_EX, o que toma o valor da chamada fica na linha da lista de argumentos, como no PCOV ([15134ac](https://github.com/danie1net0/sonda/commit/15134ac714dbb68d99b464d4caa99bb9be9dd034))
* **visitor:** fecha o corpo sem chaves que um ?> termina depois do <?php seguinte ([a0e64c4](https://github.com/danie1net0/sonda/commit/a0e64c49f989012e8dea753a096bce2aefb8b068))
* **visitor:** heredoc e nowdoc contam na linha em que o texto começa ([79292a0](https://github.com/danie1net0/sonda/commit/79292a05736b606c872bf07beaa567a7fb76d466))
* **visitor:** no PHP 8.5, só o cast que o PHP dobra é avaliado antes na variável estática ([ca8013d](https://github.com/danie1net0/sonda/commit/ca8013d4cf7fd6167b7daa43ec3481cf2f479c0e))
* **visitor:** numa view, o recuo antes de uma diretiva cuja condição dá código mais adiante conta na linha dele ([89cbe08](https://github.com/danie1net0/sonda/commit/89cbe0810fea6e4ffe1cf10c20111d13b6fa5b2f))
* **visitor:** numa view, o recuo de uma linha onde nada mais dá código conta nela, como no PCOV ([c1ba6d3](https://github.com/danie1net0/sonda/commit/c1ba6d34f6f839e0346fa33366e5d67a6d8930ed))
* **visitor:** numa view, o recuo que fecha uma lista conta na própria linha, como no PCOV ([17a59bc](https://github.com/danie1net0/sonda/commit/17a59bc1de532fd9cd7e2541ba43cff08887d9d4))
* **visitor:** o @ começa a silenciar na linha que o PHP dá ao operando, não onde ele começa ([d8d15a6](https://github.com/danie1net0/sonda/commit/d8d15a663d73ab11c221cd5dbe8f3219c883ba6f))
* **visitor:** o argumento além dos parâmetros vai como o variádico o recebe, como no PCOV ([1c0399b](https://github.com/danie1net0/sonda/commit/1c0399ba1526c685ac55daec71a4ba0a4c79c08e))
* **visitor:** o argumento seguinte que o PHP envia por um opcode que o PCOV ignora não conta depois da closure de uma linha ([813b7d6](https://github.com/danie1net0/sonda/commit/813b7d6ac7c351e1324f0ea1ad20e394df069b8c))
* **visitor:** o aviso da comparação de um case fica na linha do case ([8b8b875](https://github.com/danie1net0/sonda/commit/8b8b87565291614d5ea1e5ca4905b39e322577f2))
* **visitor:** o braço de um match no inicializador estático fica na linha do braço ([2d7a377](https://github.com/danie1net0/sonda/commit/2d7a3773997c65a9023abac8cb891e93e7c8c98c))
* **visitor:** o código que o PHP não alcança por caminho nenhum fica sem linha, como no PCOV ([7f3726d](https://github.com/danie1net0/sonda/commit/7f3726d895b6d90a424a7a379317d4e77fad309a))
* **visitor:** o corpo vazio sem chaves ganha chaves para a sonda do salto sobre o else ([da56706](https://github.com/danie1net0/sonda/commit/da56706f0dbefa18b6b47fedc90b898b410aebb5))
* **visitor:** o declare cujo corpo não chega ao fim também não deixa o PHP seguir depois dele ([90431af](https://github.com/danie1net0/sonda/commit/90431afd7e362e507419b54c0f8526360d988027))
* **visitor:** o fim de um match fica na linha em que o PHP termina de compilar o último braço ([ec51b38](https://github.com/danie1net0/sonda/commit/ec51b3831d9cbe184e1f0c874368568ab9b54310))
* **visitor:** o fim do arquivo onde o HTML acaba conta as linhas como o parser, por quebra de linha ([2d0dcc3](https://github.com/danie1net0/sonda/commit/2d0dcc3ec4320bd319b15e2e2d54aaac7fe2364b))
* **visitor:** o fim do arquivo onde o HTML acaba conta as linhas como o PHP, também pelo retorno de carro sozinho ([8c15f46](https://github.com/danie1net0/sonda/commit/8c15f462baefe2cc2d1f3cf7c7494371c3bef9b9))
* **visitor:** o HTML que começa com uma linha em branco fica na linha em que o PHP o imprime onde o código da última linha dele abre um grupo próprio no php-code-coverage ([9b923b5](https://github.com/danie1net0/sonda/commit/9b923b5db4a176f93787d770cd4158ac5af5f781))
* **visitor:** o HTML que começa com uma linha em branco fica na linha em que o PHP o imprime quando nenhum código vem depois, como no PCOV ([96a61dc](https://github.com/danie1net0/sonda/commit/96a61dc14ba690067f34032a1dcdf5a4058e5558))
* **visitor:** o HTML só de brancos no fim da lista conta na linha em que termina onde a função ou o arquivo retorna ali ([07bb4a0](https://github.com/danie1net0/sonda/commit/07bb4a050c100b76eec60823c1ca4890b475e0ee))
* **visitor:** o inicializador estático cujo código começa depois da linha da variável conta essa linha ([40825ae](https://github.com/danie1net0/sonda/commit/40825ae3bd5b377c34d99dd093c4ffcf52e18e46))
* **visitor:** o label de uma closure ou de uma função declarada no código morto não torna alcançável o resto da lista ([db65cda](https://github.com/danie1net0/sonda/commit/db65cdabd8d212f8c5d841b74e37bc121913b431))
* **visitor:** o match cuja condição que encerra a dobra termina numa parte dobrada conta a primeira linha ([4378699](https://github.com/danie1net0/sonda/commit/4378699e5dab1f761cb26c85b1ef20d873a3849a))
* **visitor:** o match sobre um valor constante, ou depois de um operando dobrado, não conta a primeira linha ([59a5ca8](https://github.com/danie1net0/sonda/commit/59a5ca84f8d3867fa46b020b011b3270137e9b42))
* **visitor:** o match sobre uma variável da função compara os braços com ela como está ([3df8026](https://github.com/danie1net0/sonda/commit/3df802677e44ee7a0edd790f808ba9015ba615de))
* **visitor:** o membro de um `?->` interpolado numa string conta com a instrução ([1981b9e](https://github.com/danie1net0/sonda/commit/1981b9eadd8569ced905b446558e27b747405d94))
* **visitor:** o método estático que o PHP resolve na compilação recebe os argumentos pelos parâmetros declarados ([3540988](https://github.com/danie1net0/sonda/commit/3540988459941b8e9c95349015143e56ac04b7d5))
* **visitor:** o nome dobrado de uma propriedade fica na linha do assunto ([ff19641](https://github.com/danie1net0/sonda/commit/ff19641efdb1ca0b5c30dced076c22e9408b4814))
* **visitor:** o operando esquerdo literal ou constante dobrada não dá código, e a operação fica na linha do direito ([b2155b5](https://github.com/danie1net0/sonda/commit/b2155b56b2b484cd4cea7f111e7f7eae33d88497))
* **visitor:** o PHP só dobra um cast ao compilar a partir do 8.5 ([34208c7](https://github.com/danie1net0/sonda/commit/34208c7bf9cdfc1e4cb76751b6646bd4e44495c9))
* **visitor:** o primeiro item de um inicializador estático com chave literal começa na linha do valor ([3b0bad3](https://github.com/danie1net0/sonda/commit/3b0bad32b20ea71e9b0606aed7286bd95622ddee))
* **visitor:** o que o ?-> pula com o valor nulo conta com a sonda do valor não nulo, não com a instrução ([f78e76b](https://github.com/danie1net0/sonda/commit/f78e76b66e02eef2773de1334124a6637dae9c39))
* **visitor:** o resto de um corpo que começa na linha de um parâmetro só conta as linhas em que o PHP compila código ([12f15d3](https://github.com/danie1net0/sonda/commit/12f15d35a7f1056b847715d2cd4c01c03736074e))
* **visitor:** o RETURN 1 do arquivo na última linha, quando ela tem mais que brancos, ganha uma sonda própria ([b649dcb](https://github.com/danie1net0/sonda/commit/b649dcba89c989c2f6b6bb8863a2a89bafca7b5c))
* **visitor:** o rótulo de goto fica sem linha, como no PCOV ([0d869c3](https://github.com/danie1net0/sonda/commit/0d869c35da0d93e63ffdf72fdc4cfe4aab7d5ce0))
* **visitor:** o salto sobre o else de um if com match conta no fim do corpo que chega ao fim ([bfed7e1](https://github.com/danie1net0/sonda/commit/bfed7e15d51e5b7682519d29dd3df18e7989199b))
* **visitor:** o salto sobre o else na linha que o PHP dá à condição, também sem match ([5d53dc7](https://github.com/danie1net0/sonda/commit/5d53dc741a91be9989a13c094560c6a04512a1ed))
* **visitor:** o ternário que o PHP dobra no inicializador estático fica na linha do literal que ele escolhe ([696618f](https://github.com/danie1net0/sonda/commit/696618f04ce9ae880d47c8f55f8a6c27acecd40d))
* **visitor:** o último braço de um match sem default só conta quando o match dá um valor ([5815990](https://github.com/danie1net0/sonda/commit/581599001aebed095d34fe14c887ab7172e9c809))
* **visitor:** o último braço que termina numa arrow function ou num closure acaba na linha em que o PHP os fecha ([4f77f77](https://github.com/danie1net0/sonda/commit/4f77f77e92cff96541d5f68aff65f76370616ea7))
* **visitor:** o valor de um curto-circuito mandado a uma função do PHP não conta a linha, e o código depois dele conta ([e963ed3](https://github.com/danie1net0/sonda/commit/e963ed3041726cf101fcfa049a2d06725f929d6b))
* **visitor:** o valor de um curto-circuito ou de um ternário termina na linha em que o último operando termina de compilar ([b982e4e](https://github.com/danie1net0/sonda/commit/b982e4e453a96c1c4391c377e1fc2cf74baed1e7))
* **visitor:** o valor mandado a uma função do usuário vai por SEND_VAL_EX, seja qual for a ordem de carga ([0be1e9d](https://github.com/danie1net0/sonda/commit/0be1e9d8886f841a032b711028e7da1f7c8e505d))
* **visitor:** o valor que o (void) joga fora não faz a linha do `?->` rodar com o valor nulo ([f166158](https://github.com/danie1net0/sonda/commit/f166158d0662daa32f72f17ec9e4005d1e1ed61c))
* **visitor:** o yield e o yield from de um match são compilados a partir do match, como o return ([425944d](https://github.com/danie1net0/sonda/commit/425944dbad2eb66e5daac3f1e4400b404e3c5004))
* **visitor:** os operandos de um array que o PHP dobra ficam sem sonda ([5ad08f8](https://github.com/danie1net0/sonda/commit/5ad08f8c3003acfbb5c760de4cd51c7522667429))
* **visitor:** sem sonda de linha no operando esquerdo dobrado de && e || numa condição ([389286e](https://github.com/danie1net0/sonda/commit/389286e50b2b5ad2248c2b98e12a7f8a4a203c5d))
* **visitor:** sem sonda do salto sobre o else depois de um corpo que não chega ao fim ([eeb9b8e](https://github.com/danie1net0/sonda/commit/eeb9b8ebda7af5826bff190c5cadf125c0c7ffdd))
* **visitor:** um argumento desempacotado depois de uma arrow function só dá código pelo seu valor ([1be6620](https://github.com/danie1net0/sonda/commit/1be6620559585105763eaaaa2b6c9486ca3eb4a7))
* **visitor:** um bloco solto não conta linha própria ([d04fa40](https://github.com/danie1net0/sonda/commit/d04fa40715d31c93cf9ce280a27d3e06af63be99))
* **visitor:** um corpo só de blocos sem código conta a chave que fecha a função ([cda44b3](https://github.com/danie1net0/sonda/commit/cda44b3ee8250c46bf5aa3ce16bd372f5e9ffadc))
* **visitor:** um echo na linha de um parâmetro conta as outras linhas dele ([c9bdd28](https://github.com/danie1net0/sonda/commit/c9bdd28e1b5b8309e51062e45ce336be166d9094))
* **visitor:** um literal depois da arrow function não conta a linha onde ela termina ([3ac1107](https://github.com/danie1net0/sonda/commit/3ac1107e26beabc8c473bf7df3ac063bbe891fa1))
* **visitor:** um match sobre uma variável não dá código na linha em que começa ([d89d72f](https://github.com/danie1net0/sonda/commit/d89d72f4d636b7d251074084f59f7d56d0f846b2))
* **visitor:** uma arrow function não toma as linhas de uma classe anônima que cria ([594fa27](https://github.com/danie1net0/sonda/commit/594fa277eb551c9549123e50329d17b965660609))
* **visitor:** uma classe nas chaves de um bloco no topo do arquivo também é ligada na compilação ([28e3d2f](https://github.com/danie1net0/sonda/commit/28e3d2f66ab39e4e82f9c76e655926ef178f4521))
* **visitor:** uma concatenação de literais fica na linha do token depois dela, onde o parser a dobra ([7c90238](https://github.com/danie1net0/sonda/commit/7c90238e6c4abc080d2b862fc6b3d3f956e67f8c))
* **visitor:** uma instrução que começa com um match sobre uma variável não conta a primeira linha ([08f0145](https://github.com/danie1net0/sonda/commit/08f01456fa3a82d1097cc5993a35f71fd20e3e9e))
* **visitor:** valor dobrado no inicializador de uma variável estática conta na linha da variável ([2b554d9](https://github.com/danie1net0/sonda/commit/2b554d9a36b17491c4352b63fe117a4d2e98f8f9))
* **visitor:** valores que o PHP dobra depois de uma arrow function não dão código na linha onde ela termina ([d3ca4a2](https://github.com/danie1net0/sonda/commit/d3ca4a2d974f9125404d153f6223a58de6c90aec))
* **wrapper:** cede o file:// ao wrapper de outro que tomou o lugar do sonda ([2fb9977](https://github.com/danie1net0/sonda/commit/2fb99773203ce581b257857ce6d5f009e21a9e64))
* **wrapper:** o wrapper desregistrado durante uma operação não volta ao fim dela ([7c59b04](https://github.com/danie1net0/sonda/commit/7c59b0444bc841e899c6a3a7a3bb7cd517c68fcf))
* **wrapper:** uma abertura que falha dá só o aviso do PHP, com o nome da função chamada ([6151df6](https://github.com/danie1net0/sonda/commit/6151df663c23de753a5511dc25146397fbe395f3))


### Performance Improvements

* **bootstrap:** um só Instrumenter para as classes e as views ([1c282d7](https://github.com/danie1net0/sonda/commit/1c282d7beed62584a4bf858623f9b3f4d36d6b83))
* **hits:** o que dura a execução inteira fica fora do backup das propriedades estáticas ([5857454](https://github.com/danie1net0/sonda/commit/5857454a5787922795dfcd57d070dee6865ceee6))


### Reverts

* **visitor:** o fim do arquivo sem quebra de linha volta a não ganhar sonda própria ([8b718cb](https://github.com/danie1net0/sonda/commit/8b718cb0c644ed91fbf47def3e22c87d065423f3))

## [1.18.6](https://github.com/danie1net0/sonda/compare/v1.18.5...v1.18.6) (2026-11-20)


### Bug Fixes

* **autoload:** classes do Sonda vêm sempre da cópia que roda ([0b7ffa6](https://github.com/danie1net0/sonda/commit/0b7ffa6cc0bdb652f14e42f0c2999b4b28c9d3d4)), closes [#13](https://github.com/danie1net0/sonda/issues/13)
* **autoloader:** a classe instrumentada aparece com o próprio arquivo ([563a61c](https://github.com/danie1net0/sonda/commit/563a61c32dde43da688acb7a6e623379caa935b5)), closes [#19](https://github.com/danie1net0/sonda/issues/19)
* **bootstrap:** mede o que o runner carrega antes do bootstrap ([6d9b86d](https://github.com/danie1net0/sonda/commit/6d9b86d607a0ab15a83fe0da0c7ff6ea2efffe1e)), closes [#13](https://github.com/danie1net0/sonda/issues/13)
* **cli:** acha o phpunit.dist.xml ([60894e9](https://github.com/danie1net0/sonda/commit/60894e9992203fe41eb5ff29924c20d1ab4f3a72)), closes [#18](https://github.com/danie1net0/sonda/issues/18)
* **instrumenter:** deixa sem sonda o ?-> que abre uma expressão interpolada ([602b4e1](https://github.com/danie1net0/sonda/commit/602b4e1e6a259769a8fcc3030e50696d4d5479fe)), closes [#14](https://github.com/danie1net0/sonda/issues/14)
* **instrumenter:** get_defined_vars() sem a referência do modo rápido e __COMPILER_HALT_OFFSET__ do arquivo original ([63b44a0](https://github.com/danie1net0/sonda/commit/63b44a0321688cd3cad19432ad1f9297a1da26fc)), closes [#15](https://github.com/danie1net0/sonda/issues/15) [#16](https://github.com/danie1net0/sonda/issues/16)
* **report:** lista em ordem as linhas descobertas ([2206cc7](https://github.com/danie1net0/sonda/commit/2206cc752c0a6e366489bc849b10ff5be45b225d)), closes [#17](https://github.com/danie1net0/sonda/issues/17)

## [1.18.5](https://github.com/danie1net0/sonda/compare/v1.18.4...v1.18.5) (2026-11-07)


### Performance Improvements

* **hits:** guarda cada par de arquivo e probes uma vez, numa tabela por run ([af769a6](https://github.com/danie1net0/sonda/commit/af769a6fc88702f8bb5b58cd71043bdc207396ce))

## [1.18.4](https://github.com/danie1net0/sonda/compare/v1.18.3...v1.18.4) (2026-11-06)


### Performance Improvements

* **run:** compartilha strings e hit sets repetidos ao carregar as runs ([42ccb0a](https://github.com/danie1net0/sonda/commit/42ccb0afcb4afa4df4c022d4001b6a823ad2d965))

## [1.18.3](https://github.com/danie1net0/sonda/compare/v1.18.2...v1.18.3) (2026-11-06)


### Bug Fixes

* **cli:** preserva a configuração do runner e os valores opcionais ([60f99d8](https://github.com/danie1net0/sonda/commit/60f99d853859ddc673c1db6c632817f50961a738))

## [1.18.2](https://github.com/danie1net0/sonda/compare/v1.18.1...v1.18.2) (2026-11-06)


### Bug Fixes

* **blade:** marca a tag de componente só no início e alinha as compilações pelo texto ([1383998](https://github.com/danie1net0/sonda/commit/13839981804001c5d2466b0aa6db631e19727f1d))

## [1.18.1](https://github.com/danie1net0/sonda/compare/v1.18.0...v1.18.1) (2026-11-06)


### Bug Fixes

* recognize generated Livewire slot cleanup ([2b93786](https://github.com/danie1net0/sonda/commit/2b937867dc10f097fabdc4cb352fd48f315b87b0))

# [1.18.0](https://github.com/danie1net0/sonda/compare/v1.17.0...v1.18.0) (2026-11-05)


### Bug Fixes

* **cli:** não confunde o valor de uma opção do runner com um caminho de teste ([f70e387](https://github.com/danie1net0/sonda/commit/f70e387f2e902e59f552b39ad8d5f97ee9d94a57))


### Features

* respeita os arquivos excluídos com <exclude><file> no phpunit.xml ([04fee40](https://github.com/danie1net0/sonda/commit/04fee408a8b0ff4251d1d59f6e36056c3fda0285))

# [1.17.0](https://github.com/danie1net0/sonda/compare/v1.16.2...v1.17.0) (2026-11-04)


### Bug Fixes

* **report:** exige o php-code-coverage 14.3, o primeiro com o registro de analisadores por configuração ([1f5365f](https://github.com/danie1net0/sonda/commit/1f5365fd2976dfda0a268b83a8c41426e5f41f5d)), closes [#9](https://github.com/danie1net0/sonda/issues/9)


### Features

* **report:** suporte ao PHPUnit 13 e ao php-code-coverage 14 ([b585e85](https://github.com/danie1net0/sonda/commit/b585e855ded528c64057e5d5f4695db672f0fcdc)), closes [#9](https://github.com/danie1net0/sonda/issues/9)

## [1.16.2](https://github.com/danie1net0/sonda/compare/v1.16.1...v1.16.2) (2026-11-03)


### Bug Fixes

* **compare:** o --parallel só vai para o Pest, o ParaTest não conhece a opção ([28a619d](https://github.com/danie1net0/sonda/commit/28a619de47ad5e78c894432af0da1a4d0a777731)), closes [#10](https://github.com/danie1net0/sonda/issues/10)

## [1.16.1](https://github.com/danie1net0/sonda/compare/v1.16.0...v1.16.1) (2026-11-03)


### Bug Fixes

* **cache:** a pasta privada é do usuário que roda o processo, não do dono do script ([a426aff](https://github.com/danie1net0/sonda/commit/a426aff172425b56f4029d1126cfcbb5b4d2af16))
* **compare:** o lado sonda roda sem Xdebug, e as mensagens do script saem em inglês ([94d5f4e](https://github.com/danie1net0/sonda/commit/94d5f4ed3950ddaa4d8765a1d17192efd30009ac))
* **compare:** o pacote do Composer leva os scripts que o sonda compare roda ([73d7981](https://github.com/danie1net0/sonda/commit/73d79814dbb823d04ddca95b79974c75e24141d8)), closes [#8](https://github.com/danie1net0/sonda/issues/8)
* **compare:** os workers do Xdebug mantêm as extensões do conf.d do PHP ([0454c55](https://github.com/danie1net0/sonda/commit/0454c5573342161a7832d59a67b1cd1e94b16a2e)), closes [#7](https://github.com/danie1net0/sonda/issues/7)
* **config:** caminhos com ../ no phpunit.xml resolvem a partir da pasta dele ([4c94863](https://github.com/danie1net0/sonda/commit/4c94863c1059a3f65cb45aabb414013793417ae6)), closes [#5](https://github.com/danie1net0/sonda/issues/5)
* **report:** o processo do sonda usa o memory_limit que o phpunit.xml dá aos testes ([48ba59f](https://github.com/danie1net0/sonda/commit/48ba59fd8343cf8cf7531f2337fbb3f0c0cb7340)), closes [#6](https://github.com/danie1net0/sonda/issues/6)

# [1.16.0](https://github.com/danie1net0/sonda/compare/v1.15.0...v1.16.0) (2026-10-31)


### Features

* the CLI, the README and the contributor files speak English ([6e72d66](https://github.com/danie1net0/sonda/commit/6e72d6663f3fbccb0b446281c9594483d111064c))

# [1.15.0](https://github.com/danie1net0/sonda/compare/v1.14.5...v1.15.0) (2026-10-30)


### Features

* sonda --version mostra a versão do executável ([8e8a744](https://github.com/danie1net0/sonda/commit/8e8a7440c51e3c6f999f8e5bdd954a4d350fab04))

## [1.14.5](https://github.com/danie1net0/sonda/compare/v1.14.4...v1.14.5) (2026-10-29)


### Bug Fixes

* o wrapper de include resolve a cópia instrumentada com o wrapper do próprio PHP ([bf677e2](https://github.com/danie1net0/sonda/commit/bf677e2ed90aa3ad314fbbbb0855331e91bfacd7))


### Performance Improvements

* o fingerprint do instrumentador é calculado uma vez por processo ([736eb12](https://github.com/danie1net0/sonda/commit/736eb12859b506e71e89b66f07876927ba451da2))

## [1.14.4](https://github.com/danie1net0/sonda/compare/v1.14.3...v1.14.4) (2026-10-28)


### Bug Fixes

* o wrapper de include não prende mais memória a cada operação ([e02249a](https://github.com/danie1net0/sonda/commit/e02249ae8dc76023978a3512030721223507c4f1))

## [1.14.3](https://github.com/danie1net0/sonda/compare/v1.14.2...v1.14.3) (2026-10-28)


### Performance Improvements

* o wrapper de include guarda o stat de vendor e do diretório alvo ([3950c7f](https://github.com/danie1net0/sonda/commit/3950c7ff52d1f64d851e8450d67e4f73ddf80e53))

## [1.14.2](https://github.com/danie1net0/sonda/compare/v1.14.1...v1.14.2) (2026-10-27)


### Bug Fixes

* o wrapper de include só entra quando o source tem arquivos fora do autoloader ([5a73413](https://github.com/danie1net0/sonda/commit/5a734134da3f952eca5a98bd415dce5110a12eb5))

## [1.14.1](https://github.com/danie1net0/sonda/compare/v1.14.0...v1.14.1) (2026-10-27)


### Bug Fixes

* **relatorios:** o Code Quality de um MR que não mexe no source fica vazio ([136afcb](https://github.com/danie1net0/sonda/commit/136afcb3a58d42078499689f25fb529b0abe241a))

# [1.14.0](https://github.com/danie1net0/sonda/compare/v1.13.3...v1.14.0) (2026-10-27)


### Features

* mede os arquivos do source carregados por include ou require direto ([f807365](https://github.com/danie1net0/sonda/commit/f807365b1489d75174f26ed536c6da26089a74d5))

## [1.13.3](https://github.com/danie1net0/sonda/compare/v1.13.2...v1.13.3) (2026-10-22)


### Bug Fixes

* **phpunit:** um teste cujo arquivo ou tamanho não se lê não perde as sondas ([e748575](https://github.com/danie1net0/sonda/commit/e74857517db603208c937ec740a2cf993233ac35))

## [1.13.2](https://github.com/danie1net0/sonda/compare/v1.13.1...v1.13.2) (2026-10-21)


### Bug Fixes

* **phpunit:** lê o arquivo dos testes do Pest anterior ao 4.7, que o guarda privado ([fa5c734](https://github.com/danie1net0/sonda/commit/fa5c734cd9ffdb2ec4636f4ced62f2ccc154b58e))

## [1.13.1](https://github.com/danie1net0/sonda/compare/v1.13.0...v1.13.1) (2026-10-21)


### Bug Fixes

* **composer:** o pacote sai no Packagist como ddr/sonda ([22465f0](https://github.com/danie1net0/sonda/commit/22465f0d8a0279a34e96463df937dde65fe24db9))

# [1.13.0](https://github.com/danie1net0/sonda/compare/v1.12.0...v1.13.0) (2026-10-21)


### Features

* suporte a PHPUnit 11 e Pest 3 ([1611f1e](https://github.com/danie1net0/sonda/commit/1611f1e9b22d4cd7abbe763fa0a1a50fab0a23cc))

# [1.12.0](https://github.com/danie1net0/sonda/compare/v1.11.1...v1.12.0) (2026-10-21)


### Features

* **cli:** --map guarda o mapa do --affected onde o cache do CI alcança ([214a5a2](https://github.com/danie1net0/sonda/commit/214a5a2b5f1964812d732c75a78268fb8e276c10))
* **relatorios:** --code-quality aponta no diff do MR o que ficou sem teste ([ef5960e](https://github.com/danie1net0/sonda/commit/ef5960ee6ed1dcfda431d2a5ba8a0006f929a4dd))

## [1.11.1](https://github.com/danie1net0/sonda/compare/v1.11.0...v1.11.1) (2026-10-21)


### Bug Fixes

* **git:** --changed acha as mudanças de projeto em subdiretório do repositório ([c394fb7](https://github.com/danie1net0/sonda/commit/c394fb72e213faefb26e62f7596036d8981a1c17))

# [1.11.0](https://github.com/danie1net0/sonda/compare/v1.10.4...v1.11.0) (2026-10-19)


### Features

* **cli:** --affected roda só os testes que executam o que mudou ([b737b55](https://github.com/danie1net0/sonda/commit/b737b55ef49938af9f6e23a08d1561d8c70ec830))
* **relatorios:** --covered-by diz que testes executaram cada linha e branch ([20a459f](https://github.com/danie1net0/sonda/commit/20a459f443f4c110b3a99d3bf92667ff2933f34f))

## [1.10.4](https://github.com/danie1net0/sonda/compare/v1.10.3...v1.10.4) (2026-10-19)


### Bug Fixes

* **cli:** com piso, o projeto inteiro é medido mesmo com --changed e --files ([fe981f6](https://github.com/danie1net0/sonda/commit/fe981f6210878f013fa9abc59f5358ba836514a5))

## [1.10.3](https://github.com/danie1net0/sonda/compare/v1.10.2...v1.10.3) (2026-10-18)


### Bug Fixes

* **sondas:** if sem else antes do endif não captura o else: sintético ([5152a43](https://github.com/danie1net0/sonda/commit/5152a43345b3dba7c48f92759dcb54d242bb7ebc))

## [1.10.2](https://github.com/danie1net0/sonda/compare/v1.10.1...v1.10.2) (2026-10-18)


### Bug Fixes

* **deps:** recursion-context 7.0.1 no mínimo, a do SplObjectStorage::offsetExists ([0fbe743](https://github.com/danie1net0/sonda/commit/0fbe743827fbe655b4a8070cf77b09432e07dd35))

## [1.10.1](https://github.com/danie1net0/sonda/compare/v1.10.0...v1.10.1) (2026-10-18)


### Bug Fixes

* **blade:** o que o Blade e o Livewire escrevem em volta do template não conta como decisão ([7c9cc51](https://github.com/danie1net0/sonda/commit/7c9cc51e5b51c1b09ca529dd8855b81c9cf0d564))

# [1.10.0](https://github.com/danie1net0/sonda/compare/v1.9.0...v1.10.0) (2026-10-16)


### Features

* **cli:** sem nada mudado no source, relatórios vazios ou, com piso, o projeto inteiro ([7632624](https://github.com/danie1net0/sonda/commit/76326243dfe40db9cff06b5c88019537fe3d9661))

# [1.9.0](https://github.com/danie1net0/sonda/compare/v1.8.0...v1.9.0) (2026-10-16)


### Features

* fn& e &get ganham sonda, aviso de require direto, shebang preservado ([015ce43](https://github.com/danie1net0/sonda/commit/015ce438ccb06f94067ae379659ffbe2bb44a189))

# [1.8.0](https://github.com/danie1net0/sonda/compare/v1.7.0...v1.8.0) (2026-10-16)


### Bug Fixes

* **tools:** compare-with-xdebug.sh em lotes só toma como pasta de testes um argumento que seja pasta ([0198e61](https://github.com/danie1net0/sonda/commit/0198e61b935522a73bb3b8578ce96d5a4e03c310))


### Features

* **cli:** --text, --min-lines/--min-branches e o comando compare; suíte semanal com dependências novas ([2f80108](https://github.com/danie1net0/sonda/commit/2f80108e209fb371894943291951cef8d3dfdbd5))

# [1.7.0](https://github.com/danie1net0/sonda/compare/v1.6.0...v1.7.0) (2026-10-16)


### Bug Fixes

* **cli:** caminhos reais para os workers, para um temporário atrás de symlink não perder os dados das views ([d896e64](https://github.com/danie1net0/sonda/commit/d896e649b399ec4de519832100e441903e8e5210))


### Features

* **bootstrap:** arquivos da chave files do Composer que estão no alvo são instrumentados ([abd3426](https://github.com/danie1net0/sonda/commit/abd3426d31b37f5c045cd01a3e4f0c8bf339123f))
* **cli:** vários caminhos de teste rodam em paralelo, por uma configuração gerada ([1d4d787](https://github.com/danie1net0/sonda/commit/1d4d787591e53dc7a2090b5678ba51a1681ca05c))
* **sondas:** corpo vazio de if e de laço conta como branch; property hook de expressão ganha sonda ([ac4cee5](https://github.com/danie1net0/sonda/commit/ac4cee5708b9d5e6ea57b16d591cf5c4540dae9b))

# [1.6.0](https://github.com/danie1net0/sonda/compare/v1.5.0...v1.6.0) (2026-10-16)


### Features

* **blade:** branches das views, pastas de views de pacotes e módulos, e --views ([329aab0](https://github.com/danie1net0/sonda/commit/329aab005a0ad350d5c6a1df78aa86fa7cb66afc))

# [1.5.0](https://github.com/danie1net0/sonda/compare/v1.4.0...v1.5.0) (2026-10-16)


### Features

* **blade:** mede as views do Blade de projetos Laravel, também nos workers do ParaTest ([b90335b](https://github.com/danie1net0/sonda/commit/b90335bb0dd2b005e39566ae129818741182eecc))

# [1.4.0](https://github.com/danie1net0/sonda/compare/v1.3.0...v1.4.0) (2026-10-16)


### Features

* **cli:** --cobertura, base sem merge-base, vários caminhos em série e lotes no compare-with-xdebug ([02c36f7](https://github.com/danie1net0/sonda/commit/02c36f771423247ad55b994b8323d6a7925aa9fe))

# [1.3.0](https://github.com/danie1net0/sonda/compare/v1.2.1...v1.3.0) (2026-10-16)


### Features

* **changed:** veredito só do que mudou, com as linhas alteradas e os métodos que elas tocam ([b9aecbd](https://github.com/danie1net0/sonda/commit/b9aecbdd4031027149c330ce4e8fbe2d8906b17b))

## [1.2.1](https://github.com/danie1net0/sonda/compare/v1.2.0...v1.2.1) (2026-10-15)


### Bug Fixes

* **tools:** compare-with-xdebug.sh lê só a própria pasta de ini, sem o conf.d padrão ([cc0882e](https://github.com/danie1net0/sonda/commit/cc0882e81e7eb65ae388a028fbb7d42308264041))

# [1.2.0](https://github.com/danie1net0/sonda/compare/v1.1.2...v1.2.0) (2026-10-14)


### Features

* **estrito:** operando esquerdo de &&, ||, and e or decidindo sozinho conta como branch ([e5a40c0](https://github.com/danie1net0/sonda/commit/e5a40c0fca40f937364cc9c20065f0c46cd82dfe))

## [1.1.2](https://github.com/danie1net0/sonda/compare/v1.1.1...v1.1.2) (2026-10-14)


### Bug Fixes

* **tools:** compare.php junta o callable de primeira classe do Xdebug e só aponta cegueira onde o Sonda diz 100% ([c448f56](https://github.com/danie1net0/sonda/commit/c448f56b8cb71df16eb27a6af3d5d0584e974d1d))

## [1.1.1](https://github.com/danie1net0/sonda/compare/v1.1.0...v1.1.1) (2026-10-14)


### Bug Fixes

* cache e execuções em diretório privado do usuário ([bd49f77](https://github.com/danie1net0/sonda/commit/bd49f773220048f49437315d2a206493805e9432))

# [1.1.0](https://github.com/danie1net0/sonda/compare/v1.0.0...v1.1.0) (2026-10-14)


### Features

* comando sonda test, sem instalar nada no projeto ([845a6e5](https://github.com/danie1net0/sonda/commit/845a6e5ca9bba248aff69eb18330f3a2277745a2))

# 1.0.0 (2026-10-14)


### Bug Fixes

* arquivo temporário único no lint do corpus ([403e101](https://github.com/danie1net0/sonda/commit/403e101620fb5bda81c22494187a886327df2573))
* sondas que mudavam o comportamento ou a cobertura no contata-ai ([67851b4](https://github.com/danie1net0/sonda/commit/67851b46b0e181a5f9535ffa7ebb970af50ffe5c))


### Features

* medição com --parallel (ParaTest) ([934bca4](https://github.com/danie1net0/sonda/commit/934bca410d52313044e54e4aabd4c1557aa2c86f))
* protótipo de cobertura de linhas e branches por instrumentação do fonte ([58da2a9](https://github.com/danie1net0/sonda/commit/58da2a9e3b00986564f315a5c7babdafb1e4ddd9))
