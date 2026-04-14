# slareporttrego GLPI plugin

Plugin para GLPI 10 focado em SLA de atribuição por etapa de grupo (workflow de escalonamento).

## Funcionalidades

1. Cria uma nova etapa sempre que o ticket entra em um novo grupo de atribuição.
2. Reinicia o SLA de atribuição (1 hora) em cada nova etapa.
3. Calcula o prazo e o tempo de atribuição respeitando jornada útil por grupo (calendário).
4. Salva um registro por etapa com:
   - ticket, grupo, requisitante, técnico
   - entrada no grupo
   - prazo SLA da etapa
   - primeira atribuição
   - tempo útil até atribuição
   - indicador se ficou no prazo
5. Fornece tela de relatório em `Ferramentas > TRE-GO: Relatorios`.
6. Exporta CSV com nome no padrão:
   - `TRE-GO_relatorio_sla_groupname_datefrom_dateto`

## Tabelas do plugin

1. `glpi_plugin_slareporttrego_ticket_assign_stages`
2. `glpi_plugin_slareporttrego_group_calendars`

## Configuração de jornada por grupo

Na tela `TRE-GO: Relatorios`, seção **Jornada por Grupo**:

1. Selecione o grupo.
2. Selecione o calendário do GLPI que representa o horário de trabalho do grupo.
3. Salve a configuração.

Se não houver calendário específico para o grupo, o plugin usa fallback da entidade (quando existir) ou 24x7.

## Contributing

* Open a ticket for each bug/feature so it can be discussed
* Follow [development guidelines](http://glpi-developer-documentation.readthedocs.io/en/latest/plugins/index.html)
* Refer to [GitFlow](http://git-flow.readthedocs.io/) process for branching
* Work on a new branch on your own fork
* Open a PR that will be reviewed by a developer
