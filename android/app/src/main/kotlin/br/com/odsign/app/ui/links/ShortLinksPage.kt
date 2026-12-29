package br.com.odsign.app.ui.links

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import br.com.odsign.app.AppModel
import br.com.odsign.app.design.LinkSharing
import br.com.odsign.app.design.WebPages
import br.com.odsign.app.ui.components.ButtonKind
import br.com.odsign.app.ui.components.Callout
import br.com.odsign.app.ui.components.Chip
import br.com.odsign.app.ui.components.ConfirmDialog
import br.com.odsign.app.ui.components.ContentCard
import br.com.odsign.app.ui.components.EmptyState
import br.com.odsign.app.ui.components.FullScreenDialog
import br.com.odsign.app.ui.components.ListDivider
import br.com.odsign.app.ui.components.ListRow
import br.com.odsign.app.ui.components.LoadMoreAtTheEnd
import br.com.odsign.app.ui.components.LoadingView
import br.com.odsign.app.ui.components.MenuItem
import br.com.odsign.app.ui.components.OdsButton
import br.com.odsign.app.ui.components.OdsIconButton
import br.com.odsign.app.ui.components.OdsMenu
import br.com.odsign.app.ui.components.OdsTextField
import br.com.odsign.app.ui.components.PageGutter
import br.com.odsign.app.ui.components.PageHeader
import br.com.odsign.app.ui.components.PagedModel
import br.com.odsign.app.ui.components.Refreshable
import br.com.odsign.app.ui.components.SearchPill
import br.com.odsign.app.ui.components.SwitchRow
import br.com.odsign.app.ui.components.cardSegment
import br.com.odsign.app.ui.components.contentWidth
import br.com.odsign.app.ui.components.pagedFooter
import br.com.odsign.app.ui.components.testTagged
import br.com.odsign.app.ui.shell.FocusBar
import br.com.odsign.app.ui.theme.Ods
import br.com.odsign.core.api.ApiError
import br.com.odsign.core.domain.Tone
import br.com.odsign.core.models.ShortLink
import br.com.odsign.core.models.ShortLinkEnding
import br.com.odsign.core.models.ShortLinkStanding
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.launch

/**
 * Links curtos (Links/Index.vue, docs/modulos/links-curtos.md): encurtar um endereço, com o final sorteado ou escolhido, e a lista da conta,
 * com copiar, compartilhar, trocar o destino e excluir. As frases do que a conta pode criar vêm prontas do servidor.
 */
@Composable
fun ShortLinksPage(app: AppModel) {
    var search by remember { mutableStateOf("") }
    val pages = remember { PagedModel<ShortLink, String>({ it.id }) { app, text, cursor -> app.api.shortLinks(text, cursor?.toInt() ?: 1).slice } }
    var standing by remember { mutableStateOf<ShortLinkStanding?>(null) }
    var created by remember { mutableStateOf<ShortLink?>(null) }
    var editing by remember { mutableStateOf<ShortLink?>(null) }
    var deleting by remember { mutableStateOf<ShortLink?>(null) }
    val scope = rememberCoroutineScope()
    val c = Ods.colors

    /** Sem resposta, o formulário não aparece; a falha de conexão já é a da lista, com o Tentar de novo. */
    suspend fun loadStanding() {
        try {
            standing = app.api.shortLinkStanding()
        } catch (failure: CancellationException) {
            throw failure
        } catch (_: Exception) {
        }
    }
    fun refresh() = scope.launch {
        launch { loadStanding() }
        pages.refresh(app)
    }
    LaunchedEffect(Unit) { loadStanding() }
    LaunchedEffect(Unit) {
        snapshotFlow { search }.distinctUntilChanged().collectLatest { text ->
            if (text.isNotEmpty()) delay(300)
            pages.reload(app, text)
        }
    }
    LoadMoreAtTheEnd(app, pages)
    Refreshable(pages.refreshing, onRefresh = { refresh() }) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.TopCenter) {
            LazyColumn(
                Modifier.contentWidth().fillMaxSize().imePadding().testTagged("links"),
                state = pages.scroll,
                contentPadding = PaddingValues(start = PageGutter, end = PageGutter, top = 8.dp, bottom = 24.dp),
            ) {
                item {
                    PageHeader("Links curtos", description = "Encurte qualquer endereço com o ${standing?.domain ?: "ods.li"}. Quem abre o link vai direto para o destino.")
                }
                standing?.takeIf { it.canCreate }?.let { now ->
                    item(key = "form") {
                        CreateForm(app, now, created, Modifier.padding(top = 16.dp)) { link ->
                            created = link
                            refresh()
                        }
                    }
                }
                item { SearchPill(search, { search = it }, "Pesquisar links", Modifier.padding(vertical = 16.dp), testTag = "links-search", onClear = { search = "" }) }
                pages.error?.let { error ->
                    item { Callout(error, Modifier.padding(bottom = 16.dp), actionTitle = "Tentar de novo", action = { refresh() }) }
                }
                if (pages.items.any { it.situation == "paused" }) {
                    item { Callout("Os links pausados não abrem no momento. Fale com o administrador da conta.", Modifier.padding(bottom = 16.dp), tone = Tone.WARNING) }
                }
                val list = pages.items
                when {
                    pages.loading && list.isEmpty() -> item { LoadingView(Modifier.padding(top = 48.dp)) }
                    pages.isEmpty -> item {
                        ContentCard {
                            EmptyState(
                                "Link2", if (search.isEmpty()) "Nenhum link curto" else "Nenhum link encontrado",
                                if (search.isEmpty()) "Os links que a conta criar aparecem aqui, para copiar de novo ou excluir." else "Tente outra parte do link ou do destino.",
                            )
                        }
                    }
                    else -> itemsIndexed(list, key = { _, link -> link.id }) { index, link ->
                        Column(Modifier.fillMaxWidth().cardSegment(index == 0, index == list.lastIndex, c.card)) {
                            LinkRow(link, onEdit = { editing = link }, onDelete = { deleting = link })
                            if (index < list.lastIndex) ListDivider(inset = 16.dp)
                        }
                    }
                }
                pagedFooter(pages) { scope.launch { pages.loadMore(app) } }
                item { Box(Modifier.navigationBarsPadding()) }
            }
        }
    }
    editing?.let { link ->
        TargetEditor(app, link, onClose = { editing = null }, onSaved = { saved -> pages.edit { list -> list.map { if (it.id == saved.id) saved else it } } })
    }
    deleting?.let { link ->
        ConfirmDialog(
            title = "Excluir o link curto?",
            message = "${link.label} deixa de abrir na hora. Não dá para desfazer.",
            confirm = "Excluir",
            destructive = true,
            onConfirm = {
                scope.launch {
                    try {
                        app.show(app.api.deleteShortLink(link.id))
                        pages.edit { list -> list.filterNot { it.id == link.id } }
                        if (created?.id == link.id) created = null
                        refresh()
                    } catch (failure: Exception) {
                        app.show(failure)
                    }
                }
            },
            onDismiss = { deleting = null },
        )
    }
}

/** O endereço, a opção de escolher o final, conferido enquanto a pessoa digita, e o link pronto para copiar. */
@Composable
private fun CreateForm(app: AppModel, standing: ShortLinkStanding, created: ShortLink?, modifier: Modifier, onCreated: (ShortLink) -> Unit) {
    var url by remember { mutableStateOf("") }
    var ending by remember { mutableStateOf("") }
    var wantsEnding by remember { mutableStateOf(false) }
    var check by remember { mutableStateOf<ShortLinkEnding?>(null) }
    var errors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var error by remember { mutableStateOf<String?>(null) }
    var sending by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val c = Ods.colors
    // Com os links do mês no fim, só dá para criar escolhendo o final; sem final disponível, a opção nem aparece.
    val choosing = standing.onlyCustom || (wantsEnding && standing.refusal.custom == null)

    LaunchedEffect(ending, choosing) {
        check = null
        if (!choosing || ending.trim().length < 3) return@LaunchedEffect
        delay(350)
        try {
            check = app.api.shortLinkEnding(ending)
        } catch (failure: CancellationException) {
            throw failure
        } catch (_: Exception) {
            // O servidor confere de novo ao criar.
        }
    }

    fun create() = scope.launch {
        error = null
        errors = buildMap {
            if (url.isBlank()) put("url", "Cole aqui o endereço.")
            if (choosing && ending.isBlank()) put("ending", "Escolha o final do link.")
        }
        if (errors.isNotEmpty() || sending) return@launch
        sending = true
        try {
            val result = app.api.createShortLink(url, if (choosing) ending else null)
            url = ""
            ending = ""
            wantsEnding = false
            app.show(result.message ?: "Link curto criado.")
            onCreated(result.data)
        } catch (failure: ApiError.Validation) {
            errors = failure.errors.mapValues { it.value.firstOrNull().orEmpty() }
            if (errors.isEmpty()) error = failure.message
        } catch (failure: Exception) {
            error = app.message(failure)
        } finally {
            sending = false
        }
    }

    ContentCard(modifier) {
        Column(Modifier.fillMaxWidth().padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            error?.let { Callout(it) }
            if (standing.closed) {
                Callout(standing.refusal.link.orEmpty(), tone = Tone.WARNING)
            } else {
                if (standing.onlyCustom) Callout("${standing.refusal.link} Ainda dá para criar um com final personalizado.", tone = Tone.INFO)
                OdsTextField(
                    url, { url = it }, "Endereço", error = errors["url"], keyboardType = KeyboardType.Uri, capitalization = KeyboardCapitalization.None,
                    autoCorrect = false, imeAction = if (choosing) ImeAction.Next else ImeAction.Done, onDone = { create() }, testTag = "link-url",
                )
            }
            standing.customNote?.takeIf { standing.refusal.custom != null && !standing.closed }?.let {
                Text(it, style = MaterialTheme.typography.bodySmall, color = c.onSurfaceVariant)
            }
        }
        if (standing.refusal.link == null && standing.refusal.custom == null) {
            SwitchRow("Escolher o final do link", wantsEnding, { wantsEnding = it }, supporting = standing.customNote, testTag = "link-custom")
        }
        Column(Modifier.fillMaxWidth().padding(start = 16.dp, end = 16.dp, bottom = 16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            if (choosing) {
                val free = check?.ending
                OdsTextField(
                    ending, { ending = it }, "Final do link", error = errors["ending"] ?: check?.problem,
                    help = if (free != null) "${standing.domain}/$free está disponível." else "${standing.domain}/… com letras, números e hífen, de 3 a 40.",
                    capitalization = KeyboardCapitalization.None, autoCorrect = false, imeAction = ImeAction.Done, onDone = { create() }, testTag = "link-ending",
                )
            }
            if (!standing.closed) {
                OdsButton("Gerar link curto", { create() }, Modifier.fillMaxWidth(), loading = sending, testTag = "link-create")
            }
            created?.let { link ->
                Column(Modifier.fillMaxWidth().testTagged("link-created"), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text("Link pronto", style = MaterialTheme.typography.labelMedium, color = c.onSurfaceVariant)
                    Text(link.label, style = MaterialTheme.typography.titleMedium, color = c.onSurface)
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OdsButton("Copiar", { LinkSharing.copy(context, link.link) }, kind = ButtonKind.TONAL, icon = "Copy", testTag = "link-copy")
                        OdsButton("Compartilhar", { LinkSharing.share(context, link.link) }, kind = ButtonKind.SECONDARY, icon = "Share")
                    }
                }
            }
            if (standing.summary.isNotEmpty()) Text(standing.summary, style = MaterialTheme.typography.bodySmall, color = c.onSurfaceVariant)
        }
    }
}

/** A linha do link: o toque e o ⋮ abrem as mesmas ações. */
@Composable
private fun LinkRow(link: ShortLink, onEdit: () -> Unit, onDelete: () -> Unit) {
    var menu by remember { mutableStateOf(false) }
    val context = LocalContext.current
    ListRow(
        link.label,
        supporting = link.shownTarget(),
        onClick = { menu = true },
        testTag = "link-${link.id}",
        trailing = {
            when (link.situation) {
                "paused" -> Chip("Pausado", Tone.WARNING)
                "blocked" -> Chip("Bloqueado", Tone.DANGER)
            }
            Box {
                OdsIconButton("MoreVertical", "Ações para ${link.label}", { menu = true })
                OdsMenu(
                    menu, { menu = false },
                    listOfNotNull(
                        MenuItem("Copiar", "Copy", { LinkSharing.copy(context, link.link) }),
                        MenuItem("Compartilhar", "Share", { LinkSharing.share(context, link.link) }),
                        MenuItem("Abrir", "ExternalLink", { WebPages.open(context, link.link) }),
                        if (link.canEdit) MenuItem("Trocar destino", "Pencil", onEdit) else null,
                        if (link.manages) MenuItem("Excluir", "Trash", onDelete, danger = true, divider = true) else null,
                    ),
                )
            }
        },
    )
}

/** O destino sem o https e só com o começo: ele pode ter até 2.048 letras. */
private fun ShortLink.shownTarget(): String {
    val target = url.removePrefix("https://").removePrefix("http://")
    return if (target.length > 80) "${target.take(80)}…" else target
}

/** Trocar o destino do final personalizado, numa tela cheia por cima. */
@Composable
private fun TargetEditor(app: AppModel, link: ShortLink, onClose: () -> Unit, onSaved: (ShortLink) -> Unit) {
    var url by remember { mutableStateOf(link.url) }
    var error by remember { mutableStateOf<String?>(null) }
    var saving by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    fun save() = scope.launch {
        if (saving) return@launch
        error = null
        saving = true
        try {
            val result = app.api.retargetShortLink(link.id, url)
            app.show(result.message ?: "Destino trocado.")
            onSaved(result.data)
            onClose()
        } catch (failure: ApiError.Validation) {
            error = failure.errors["url"]?.firstOrNull() ?: failure.message
        } catch (failure: Exception) {
            error = app.message(failure)
        } finally {
            saving = false
        }
    }

    // Fechar no meio esconderia se foi salvo.
    fun close() {
        if (!saving) onClose()
    }
    FullScreenDialog(::close) {
        Column(Modifier.fillMaxSize().background(Ods.colors.canvas)) {
            FocusBar("Trocar destino", ::close, closeLabel = "Cancelar") {
                OdsButton("Salvar", { save() }, Modifier.padding(end = 12.dp), enabled = url.isNotBlank(), loading = saving, testTag = "link-save")
            }
            Column(
                Modifier.fillMaxSize().verticalScroll(rememberScrollState()).imePadding().navigationBarsPadding().padding(PageGutter),
                verticalArrangement = Arrangement.spacedBy(16.dp),
            ) {
                Text("Quem abrir ${link.label} passa a ir para o novo endereço na hora.", style = MaterialTheme.typography.bodyMedium, color = Ods.colors.onSurfaceVariant)
                OdsTextField(
                    url, { url = it }, "Endereço", error = error, keyboardType = KeyboardType.Uri, capitalization = KeyboardCapitalization.None,
                    autoCorrect = false, imeAction = ImeAction.Done, onDone = { save() }, testTag = "link-target",
                )
            }
        }
    }
}
