/* global jQuery, wp, bigwideAdmin */
jQuery($ => {
  const { images, texts } = bigwideAdmin
  const format = (text, ...values) => text.replace(/%(?:(\d)\$)?s/g, (_, n) => values[(n || 1) - 1])

  $('#bigwide-color').wpColorPicker()

  // The avatar and the banner: chosen from the media library, and cut to their shape with WordPress's cropper.
  $('.bigwide-image').each((_, element) => {
    const $box = $(element)
    const spec = images[$box.data('slot')]
    const $id = $box.find('input')
    const $img = $box.find('img')
    const $remove = $box.find('.bigwide-remove-image')
    const message = text => $box.find('.bigwide-message').text(text)

    const show = (id, url) => {
      $id.val(id)
      $remove.prop('hidden', !id)
      const src = url || $box.data('fallback')
      $img.prop('hidden', !src).attr('src', src || '')
    }

    // The largest part in the middle, as the cropper's options.
    const selection = attachment => {
      const width = attachment.get('width'), height = attachment.get('height')
      const w = Math.min(width, height * spec.ratio), h = w / spec.ratio
      const x1 = (width - w) / 2, y1 = (height - h) / 2
      return {
        aspectRatio: `${spec.ratio}:1`, handles: true, keys: true, instance: true, persistent: true,
        imageWidth: width, imageHeight: height, minWidth: spec.minSource, minHeight: spec.minSource / spec.ratio,
        x1, y1, x2: x1 + w, y2: y1 + h,
      }
    }

    $box.find('.bigwide-choose').on('click', () => {
      message('')
      const control = { id: `bigwide-${$box.data('slot')}`, params: { width: spec.width, height: spec.height, flex_width: false, flex_height: false } }
      const frame = wp.media({
        button: { text: texts.crop, close: false },
        states: [
          new wp.media.controller.Library({ title: texts.choose, library: wp.media.query({ type: 'image' }), multiple: false, date: false, suggestedWidth: spec.width, suggestedHeight: spec.height }),
          new wp.media.controller.CustomizeImageCropper({ control, imgSelectOptions: selection }),
        ],
      })
      frame.on('select', () => {
        const attachment = frame.state().get('selection').first()
        const width = attachment.get('width'), height = attachment.get('height')
        if (!(width >= spec.minSource && height >= spec.minSource / spec.ratio)) {
          message(format(texts.tooSmall, spec.minSource, spec.minSource / spec.ratio))
          frame.close()
        } else if (width == height * spec.ratio && width >= spec.min) {
          show(attachment.id, attachment.get('url'))
          message(texts.unsaved)
          frame.close()
        } else frame.setState('cropper')
      })
      frame.on('cropped', cropped => {
        const details = frame.state('cropper').get('selection')?.first()?.get('cropDetails')
        show(cropped.id, cropped.url)
        message((details && details.width < spec.min ? `${format(texts.blurred, spec.min)} ` : '') + texts.unsaved)
      })
      frame.open()
    })
    $remove.on('click', () => {
      show(0, '')
      message(texts.unsaved)
      $box.find('.bigwide-choose').trigger('focus')
    })
  })

  // The order of the rows is the order in which the browser sends them.
  $('#bigwide-form').on('click', '.bigwide-up, .bigwide-down', event => {
    const $button = $(event.currentTarget), $row = $button.closest('tr')
    if ($button.hasClass('bigwide-up')) $row.prev().before($row)
    else $row.next().after($row)
    $button.trigger('focus')
    wp.a11y.speak(texts.moved)
  })

  $('#bigwide-add-link').on('click', () => {
    const $rows = $('#bigwide-links tbody tr')
    const $row = $rows.last().clone()
    // PHP needs a different index for every row; the rows may have been moved.
    const next = 1 + Math.max(...$rows.find('select').get().map(e => +e.name.match(/\[(\d+)\]/)[1]))
    $row.find('[name]').each((_, e) => { e.name = e.name.replace(/\[\d+\]/, `[${next}]`) })
    $row.find('input').val('')
    $('#bigwide-links tbody').append($row)
    $row.find('select').trigger('focus')
  })

  // The content of a backup file.
  const NS = 'https://bigwide.net/ns/'
  const $generator = $('.bigwide-generator'), $file = $generator.find('.bigwide-file'), $moved = $generator.find('.bigwide-moved')
  const json = value => JSON.stringify(value, null, 4)
  const originOf = input => {
    const raw = input.value.trim()
    try {
      const u = new URL(/^https?:\/\//i.test(raw) ? raw : `https://${raw}`)
      const host = u.hostname.replace(/\.$/, '')
      if (/^([a-z\d]([a-z\d-]*[a-z\d])?\.)+[a-z]([a-z\d-]*[a-z\d])?$/.test(host) && !u.username && !u.password) return `https://${host}/`
    } catch { /* not a domain (yet) */ }
  }
  $generator.on('input', () => {
    const [subject, primary] = $generator.find('input').get().map(input => {
      const origin = originOf(input)
      input.setAttribute('aria-invalid', String(!origin))
      return origin
    })
    const valid = !!subject && !!primary
    $file.text(valid ? json({ subject, links: [{ rel: `${NS}primary`, href: primary }] }) : texts.noDomain)
    $generator.find('button').prop('disabled', !valid)
    $moved.prop('hidden', !valid || subject == primary).find('pre').text(valid ? json({ rel: `${NS}former-profile`, href: subject }) : '')
  })
  $generator.on('click', '.bigwide-copy', async event => {
    const $button = $(event.currentTarget)
    // Without https, browsers have no clipboard.
    const done = await Promise.resolve(navigator.clipboard?.writeText(`${$file.text()}\n`).then(() => true)).catch(() => false)
    $button.text(done ? texts.copied : texts.notCopied)
    setTimeout(() => $button.text(texts.copy), 2000)
  })
  $generator.on('click', '.bigwide-download', () => {
    const a = document.createElement('a')
    a.href = URL.createObjectURL(new Blob([`${$file.text()}\n`], { type: 'application/json' }))
    a.download = 'backup.json'
    a.click()
    setTimeout(() => URL.revokeObjectURL(a.href), 1000)
  })
})
