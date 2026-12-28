// Fixed consumer inputs only. Expected answers live in the independent PHP checker.
export function exercise(api) {
  const P = api.parseDecimal;
  const F = api.formatDecimal;
  const failure = operation => {
    try { operation(); return null; }
    catch (error) { return String(error?.name ?? 'Error'); }
  };
  const intent = (overrides = {}) => ({clientOrderId: 'order-1', symbol: 'EXAMPLE', side: 'buy', qty: P('3', 0),
    type: 'limit', limitPrice: P('10.00', 2), tif: 'day', origin: 'human', ...overrides});
  const event = (overrides = {}) => ({clientOrderId: 'order-1', execType: api.ExecType.New, status: api.OrdStatus.New,
    cumQty: P('0', 0), leavesQty: P('3', 0), avgPx: P('0.00', 2), at: 101, ...overrides});
  const state = order => ({status: order.status, cum: F(order.cumQty), leaves: F(order.leavesQty), average: F(order.avgPx)});
  const human = intent();
  const agent = intent({origin: 'agent'});
  const other = intent({origin: 'agent', clientOrderId: 'order-other'});
  const approval = {human: api.submittable(human).clientOrderId,
    no_approval: failure(() => api.submittable(agent)),
    wrong_order: failure(() => api.submittable(agent, api.approve(other, 'fixture-person', 100))),
    approved: api.submittable(agent, api.approve(agent, 'fixture-person', 100)).clientOrderId};
  let order = api.newOrder(human, 100);
  const states = [state(order)];
  order = api.applyEvent(order, event()); states.push(state(order));
  order = api.applyEvent(order, event({execType: api.ExecType.Trade, status: api.OrdStatus.PartiallyFilled,
    cumQty: P('1', 0), leavesQty: P('2', 0), avgPx: P('10.00', 2), lastQty: P('1', 0), at: 102}));
  states.push(state(order));
  order = api.applyEvent(order, event({execType: api.ExecType.Trade, status: api.OrdStatus.Filled,
    cumQty: P('3', 0), leavesQty: P('0', 0), avgPx: P('11.00', 2), lastQty: P('1', 0), at: 103}));
  states.push(state(order));
  let gap = api.newOrder(intent({qty: P('10', 0)}), 100);
  gap = api.applyEvent(gap, event({leavesQty: P('10', 0)}));
  gap = api.applyEvent(gap, event({execType: api.ExecType.Trade, status: api.OrdStatus.PartiallyFilled,
    cumQty: P('9', 0), leavesQty: P('1', 0), avgPx: P('11.00', 2), lastQty: P('1', 0), at: 105}));
  const first = api.markExecutable(order, 110);
  const again = api.markExecutable(first, 120);
  const linear = {contractType: 'linear', multiplier: P('1', 0), moneyExp: 2};
  const inverse = {contractType: 'inverse', multiplier: P('1', 0), moneyExp: 8};
  function fill(position, side, qty, price, at, instrument = linear) {
    return api.applyFill(position, {side, qty: P(qty, 0), price: P(price, 2), at}, instrument);
  }
  const positions = {}, precision = {}, inverseClose = {}, flip = {};
  for (const basis of ['fifo', 'average', 'lifo']) {
    let position = api.emptyPosition(basis);
    position = fill(position, 'buy', '2', '10.00', 1).position;
    position = fill(position, 'buy', '2', '20.00', 2).position;
    const sale = fill(position, 'sell', '2', '30.00', 3);
    positions[basis] = {realised: F(sale.realisedDelta), qty: F(sale.position.qty), average: F(api.averagePrice(sale.position, 2))};
    position = api.emptyPosition(basis);
    position = fill(position, 'buy', '1000', '10.00', 1).position;
    position = fill(position, 'buy', '2000', '10.01', 2).position;
    precision[basis] = F(fill(position, 'sell', '3000', '10.01', 3).realisedDelta);
    position = api.emptyPosition(basis, 8);
    position = fill(position, 'buy', '100', '100.00', 1, inverse).position;
    position = fill(position, 'buy', '100', '200.00', 2, inverse).position;
    inverseClose[basis] = F(fill(position, 'sell', '200', '200.00', 3, inverse).realisedDelta);
    position = fill(api.emptyPosition(basis), 'buy', '2', '10.00', 1).position;
    const flipped = fill(position, 'sell', '3', '20.00', 2);
    flip[basis] = {realised: F(flipped.realisedDelta), qty: F(flipped.position.qty),
      average: F(api.averagePrice(flipped.position, 2)), unrealised: F(api.unrealised(flipped.position, P('15.00', 2), linear))};
  }
  let display = fill(api.emptyPosition('average'), 'buy', '1', '10.00', 1).position;
  display = fill(display, 'buy', '2', '20.00', 2).position;
  return {
    decimal: {round_trip: F(P('19.99', 2)), sum: F(api.add(P('0.10', 2), P('0.20', 2))),
      float_error: failure(() => api.dec(19.99, 2)), scale_error: failure(() => P('1.00'))},
    approval,
    orders: {states, reconnect: state(gap), wrong_id: failure(() => api.applyEvent(order, event({clientOrderId: 'wrong'}))),
      illegal_transition: failure(() => api.applyEvent(order, event()))},
    timestamps: {before: order.becameExecutableAt, first: first.becameExecutableAt, again: again.becameExecutableAt,
      received: order.receivedAt, updated: order.updatedAt,
      weighted: F(api.impliedAvgPx([{qty: P('1', 0), px: P('10.00', 2)}, {qty: P('2', 0), px: P('20.00', 2)}], 2)),
      agreement: api.isReconciliationBreak(order, event({cumQty: P('3', 0), leavesQty: P('0', 0)})),
      mismatch: api.isReconciliationBreak(order, event({cumQty: P('2', 0), leavesQty: P('1', 0)}))},
    positions, precision, inverse: inverseClose,
    display: {average2: F(api.averagePrice(display, 2)), average6: F(api.averagePrice(display, 6))}, flip,
  };
}
