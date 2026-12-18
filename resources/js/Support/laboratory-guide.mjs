export const guideTracks = {
  start: {
    title: 'Começar',
    exercise: 'Confirme a unidade de trabalho',
    example: { 'Local de recepção': 'Benguela', 'Laboratório activo': 'Luanda' },
    question: 'Compare o local de recepção com a unidade seleccionada. O que faz antes de registar a amostra?',
    choices: ['Registar e mudar de laboratório no fim', 'Seleccionar Benguela e confirmar o acesso'],
    correct: 1,
    explanation: 'O laboratório activo determina onde o registo fica associado. Se a unidade certa não aparecer no menu, peça acesso ao responsável.',
  },
  samples: {
    title: 'Amostras',
    exercise: 'Compare as referências',
    example: { Etiqueta: 'EX-084', Pedido: 'EX-048' },
    question: 'Recebeu esta amostra com o pedido ao lado. Como procede?',
    choices: ['Assinalar a diferença e pedir confirmação', 'Assumir que os dois códigos são equivalentes'],
    correct: 0,
    explanation: 'Preserve as duas referências. Siga o procedimento do laboratório para esclarecer e documentar a diferença antes de prosseguir.',
  },
  quality: {
    title: 'Qualidade',
    exercise: 'Escolha a revisão em vigor',
    example: { 'PR-12 · Revisão 3': 'Em vigor', 'PR-12 · Revisão 4': 'Aprovada para amanhã' },
    question: 'Precisa de consultar o procedimento PR-12 hoje. Qual das versões utiliza?',
    choices: ['A versão mais recente que foi aprovada', 'A versão em vigor na data do trabalho'],
    correct: 1,
    explanation: 'Confirme a versão e a data de vigência. Se nenhuma estiver em vigor, peça orientação antes de iniciar o trabalho.',
  },
  inventory: {
    title: 'Inventário',
    exercise: 'Identifique o lote utilizado',
    example: { 'Caixa de luvas A': 'Lote 007', 'Caixa de luvas B': 'Lote 070' },
    question: 'As duas caixas contêm o mesmo artigo. Que dados permitem reconstruir a saída de uma delas?',
    choices: ['O lote, a quantidade, a unidade e o destino', 'A designação do material e o saldo total'],
    correct: 0,
    explanation: 'A designação identifica o artigo. O lote e o movimento permitem ligar a embalagem utilizada ao trabalho.',
  },
  commercial: {
    title: 'Comercial',
    exercise: 'Reveja a encomenda',
    example: { 'Encomenda 18': '250,00 EUR', 'Proposta 12': '250 000,00 AOA' },
    question: 'Compare a encomenda com a proposta. O que deve verificar antes de emitir a factura?',
    choices: ['Somar os montantes e usar a moeda da proposta', 'Confirmar moeda, preços e condições acordadas'],
    correct: 1,
    explanation: 'Montantes em moedas diferentes devem manter-se separados até haver condições de conversão acordadas e documentadas.',
  },
  admin: {
    title: 'Administração',
    exercise: 'Planeie o regresso ao serviço',
    example: { 'Última cópia': 'Ontem · 22h00', 'Reposição testada': 'Sem registo' },
    question: 'A cópia de segurança terminou sem erros. Como confirma que os dados podem ser recuperados?',
    choices: ['Testar a reposição em ambiente isolado e comparar os registos', 'Confirmar que o ficheiro da cópia existe'],
    correct: 0,
    explanation: 'A existência do ficheiro não demonstra que a recuperação funciona. Registe a data, os dados conferidos, o resultado e o responsável pelo teste.',
  },
}

export const guideTopics = {
  laboratory: {
    title: 'Confirme o laboratório',
    lead: 'O progresso fica guardado por laboratório.',
    tasks: [
      'Compare o nome e a rede com o pedido de acesso.',
      'Para mudar de unidade, seleccione o nome do laboratório no menu.',
    ],
  },
  account: {
    title: 'Prepare a sua conta',
    lead: 'O seu nome acompanha os registos que cria, revê ou aprova.',
    route: 'users.profile', action: 'Abrir o meu perfil',
    tasks: [
      'Confirme o nome e o endereço de correio electrónico no perfil.',
      'Guarde os códigos de recuperação num local seguro. Termine a sessão antes de sair de um computador partilhado.',
    ],
  },
  alerts: {
    title: 'Escolha os avisos',
    lead: 'Defina como pretende receber os avisos que exigem a sua atenção.',
    route: 'notification-preferences.edit', action: 'Definir notificações',
    tasks: [
      'Seleccione os canais adequados a cada categoria de aviso.',
      'Se precisar de um período de silêncio, indique o início e o fim. Guarde as preferências.',
      'Use o sino no topo para consultar notificações enquanto trabalha.',
    ],
  },
  today: {
    title: 'Organize a sua bancada',
    lead: 'A página Hoje reúne a fila do laboratório activo. Comece pelos prazos e pelas amostras que aguardam uma decisão.',
    route: 'dashboard', action: 'Ver a minha bancada',
    tasks: [
      'Seleccione um estado para filtrar a fila. Seleccione-o novamente para mostrar todos os estados.',
      'Pesquise pelo código ou nome da amostra e abra o registo para consultar o seu histórico.',
      'Se a bancada estiver vazia, limpe os filtros e confirme o laboratório activo.',
    ],
  },
  intake: {
    title: 'Identifique a amostra',
    lead: 'A referência do pedido deve acompanhar a amostra desde a recepção.',
    route: 'vap_samples.index', action: 'Abrir a recepção',
    tasks: [
      'Confirme o cliente, o local de origem e a referência do pedido. Compare a identificação recebida com a documentação.',
      'Escolha o registo individual ou em lote. Reveja os identificadores antes de guardar.',
      'Registe as diferenças pelo procedimento do laboratório. Se tiver dúvidas sobre a aceitação, peça uma decisão ao responsável.',
    ],
  },
  queue: {
    title: 'Leia a fila de trabalho',
    lead: 'Use o código da amostra como ponto de partida para consultar o processo.',
    route: 'vap_samples.queue', action: 'Consultar a fila',
    tasks: [
      'Filtre por estado ou procure o código comunicado na recepção.',
      'Confira o prazo, o responsável e eventuais impedimentos no dossier antes de passar à etapa seguinte.',
    ],
  },
  bench: {
    title: 'Consulte a folha de trabalho',
    lead: 'A folha de trabalho reúne o contexto necessário para interpretar um resultado.',
    route: 'analysis.index', action: 'Ver análises',
    tasks: [
      'Localize a análise pelo código e confirme a amostra, o método em vigor e a unidade de apresentação.',
      'Verifique a sua autorização para a tarefa. Preserve o registo original e justifique qualquer correcção.',
      'Consulte o estado de revisão e a pessoa responsável pelo passo seguinte.',
    ],
  },
  release: {
    title: 'Confira a emissão',
    lead: 'Antes de partilhar um boletim, identifique a versão e o destinatário.',
    route: 'qualitycertificates.index', action: 'Consultar certificados',
    tasks: [
      'Compare o cliente, os identificadores e os resultados com os registos revistos.',
      'Confirme a aprovação e a autorização para emitir. Numa alteração, preserve a ligação à versão anterior e o motivo.',
    ],
  },
  deviations: {
    title: 'Acompanhe um desvio',
    lead: 'Um desvio pode afectar mais de um registo. O histórico ajuda a acompanhar a decisão.',
    route: 'vap_non_conformities.index', action: 'Consultar não conformidades',
    tasks: [
      'Identifique o trabalho afectado e preserve a descrição do ocorrido, a data e as evidências.',
      'Confirme quem avalia o impacto e acompanha as acções. Consulte a decisão registada antes de retomar o trabalho.',
    ],
  },
  stock: {
    title: 'Localize um artigo',
    lead: 'Distingua o artigo no catálogo das unidades disponíveis em cada local.',
    route: 'vap-inventory.items.index', action: 'Consultar inventário',
    tasks: [
      'Procure o artigo por nome ou referência. Confirme o laboratório, o armazém e a unidade.',
      'Consulte os lotes, as datas aplicáveis e o estado de utilização antes de considerar o saldo disponível.',
    ],
  },
  requests: {
    title: 'Planeie a reposição',
    lead: 'Uma necessidade identifica o que falta e quem precisa do material.',
    route: 'vap-inventory.needs.index', action: 'Ver necessidades',
    tasks: [
      'Verifique as existências disponíveis e os pedidos ainda em aberto.',
      'Confirme o departamento, a quantidade, a unidade e a data em que o artigo será necessário.',
    ],
  },
  orders: {
    title: 'Reveja uma encomenda',
    lead: 'O número da encomenda liga o pedido ao fornecedor e às entregas.',
    route: 'vap-inventory.orders.index', action: 'Ver encomendas',
    tasks: [
      'Confira o fornecedor, a referência de cada artigo e a moeda dos preços.',
      'Compare as quantidades pedidas com as recebidas. Consulte os saldos por moeda e as entregas em falta.',
    ],
  },
  transfers: {
    title: 'Siga uma transferência',
    lead: 'Cada movimento deve permitir localizar o material na origem e no destino.',
    route: 'vap-inventory.transfers.index', action: 'Consultar transferências',
    tasks: [
      'Identifique os armazéns de saída e de destino. Confirme o artigo, o lote e a quantidade.',
      'Consulte o estado da transferência e confirme a recepção com a equipa de destino antes de fechar uma divergência.',
    ],
  },
  suppliers: {
    title: 'Consulte a avaliação',
    lead: 'A adequação de um fornecedor depende do produto ou serviço em causa.',
    route: 'supplier-assessments.index', action: 'Consultar avaliações',
    tasks: [
      'Verifique o âmbito da avaliação, a decisão e a próxima data de revisão.',
      'Se a avaliação estiver pendente ou vencida, confirme a decisão com o responsável pela compra.',
    ],
  },
  customers: {
    title: 'Confirme o cliente',
    lead: 'Um cliente pode ter vários locais e contactos para fins diferentes.',
    route: 'customers.index', action: 'Consultar clientes',
    tasks: [
      'Pesquise pelo nome ou NIF antes de criar uma nova ficha.',
      'Distinga o local de recolha, o contacto autorizado a receber resultados e os dados de facturação.',
    ],
  },
  proposals: {
    title: 'Reveja o pedido',
    lead: 'O acordo com o cliente define o trabalho a realizar.',
    route: 'vap-proposals.index', action: 'Consultar propostas',
    tasks: [
      'Confirme o âmbito, os prazos, as condições e a versão enviada.',
      'Consulte a decisão do cliente. Esclareça alterações ao pedido antes de avançar.',
    ],
  },
  quotes: {
    title: 'Confira a proforma',
    lead: 'Use a proforma para rever as condições comerciais antes da emissão.',
    route: 'quotes.index', action: 'Ver proformas',
    tasks: [
      'Compare cliente, local, serviços, quantidades e validade com a proposta acordada.',
      'Confira os preços, os descontos e o total. Uma cópia deve ser revista como um novo documento.',
    ],
  },
  invoices: {
    title: 'Siga a origem da factura',
    lead: 'Antes de emitir, confirme a ligação entre a factura e o serviço prestado.',
    route: 'invoices.index', action: 'Consultar facturas',
    tasks: [
      'Confirme a entidade, o NIF e o documento de origem. Verifique se o serviço já foi facturado.',
      'Confira as linhas, os valores e o vencimento. Distinga emissão de pagamento.',
    ],
  },
  receipts: {
    title: 'Reconcilie os pagamentos',
    lead: 'O recibo liga um pagamento à factura a que diz respeito.',
    route: 'receipts.index', action: 'Ver recibos',
    tasks: [
      'Localize a factura e confirme a data, o meio de pagamento e o valor recebido.',
      'Compare o montante documentado com o saldo em aberto. Encaminhe diferenças para a equipa financeira.',
    ],
  },
  credits: {
    title: 'Reveja as notas de crédito',
    lead: 'Uma nota de crédito corrige a factura de origem e reduz o saldo em aberto.',
    route: 'creditnotes.index', action: 'Consultar notas de crédito',
    tasks: [
      'Compare a factura e os créditos anteriores. Confirme se a correcção abrange uma parte ou a totalidade do saldo.',
      'Confira as quantidades, o IVA e o valor final. Guarde a justificação com os documentos de suporte.',
    ],
  },
  identity: {
    title: 'Confirme a identificação',
    lead: 'Estes dados gerais podem aparecer nos documentos de várias unidades. Compare-os com os dados oficiais.',
    route: 'generalsettings.index', action: 'Consultar dados gerais',
    tasks: [
      'Confira o nome, a morada e o contacto. Um campo preenchido ainda pode estar desactualizado.',
      'Confirme a direcção e a entidade responsável antes de usar estes dados em documentos.',
    ],
  },
  team: {
    title: 'Reveja os acessos da equipa',
    lead: 'Confira as contas activas no laboratório seleccionado. Uma conta verificada não demonstra competência técnica.',
    route: 'users.index', action: 'Consultar utilizadores',
    tasks: [
      'Compare os membros da equipa com a lista em vigor. Assinale contas partilhadas ou acessos que já não são necessários.',
      'Confirme as funções atribuídas e as autorizações para executar, rever e aprovar trabalho.',
    ],
  },
  signing: {
    title: 'Verifique a assinatura',
    lead: 'A verificação compara as chaves configuradas no sistema. Não confirma a habilitação fiscal da entidade.',
    route: 'generalsettings.index', params: { area: 'seguranca' }, action: 'Rever a configuração da assinatura',
    tasks: [
      'Confira o estado do par de chaves e o número de validação com o responsável pela emissão.',
      'Se houver uma divergência, suspenda a emissão e contacte o administrador. Nunca partilhe a chave privada.',
    ],
  },
  recovery: {
    title: 'Prepare a recuperação',
    lead: 'Defina com a equipa quem pode recuperar os dados e como confirmar o regresso ao serviço.',
    route: 'systembackups.backups', action: 'Consultar cópias de segurança',
    tasks: [
      'Localize a última cópia e confira a data e o destino. Confirme que o acesso está limitado à equipa autorizada.',
      'Consulte o registo do último teste de reposição. Para praticar, use o exemplo deste percurso.',
    ],
  },
  templates: {
    title: 'Confira os modelos de emissão',
    lead: 'Um modelo predefinido determina a apresentação dos documentos. Reveja uma pré-visualização antes de o colocar em uso.',
    route: 'report-studios.index', action: 'Consultar modelos',
    tasks: [
      'Escolha o tipo de documento e identifique o modelo activo. Confirme a entidade, os contactos e a versão aprovada.',
      'Confira a paginação e a legibilidade das referências, datas e assinaturas no formato de saída.',
    ],
  },
}
